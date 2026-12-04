<?php

namespace classes\system;

use classes\plugins\SafeMySQL;
use classes\plugins\HTTPRequester;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-finance 9112 | @ee-intent settle each financial operation once using merchant records
final class PaymentService {
    private readonly SafeMySQL $db;

    public function __construct(private readonly ?\Closure $transport = null) {
        $this->db = SafeMySQL::gi();
    }

    private function gateway(string $provider, ?string $mode = null): PaymentGateway {
        if (!in_array($provider, ['yookassa', 'tbank'], true)) {
            throw new \InvalidArgumentException('Unknown payment provider.');
        }
        $env = 'EE_' . strtoupper($provider) . '_';
        $flag = getenv($env . 'TEST');
        $envMode = match ($flag) {
            false, '', '1' => 'test',
            '0' => 'live',
            default => throw new \RuntimeException('Invalid payment environment mode.'),
        };
        $mode ??= (string) (SysClass::getOption('payments.' . $provider . '.mode') ?: $envMode);
        if (!in_array($mode, ['test', 'live'], true)) {
            throw new \RuntimeException('Invalid payment mode.');
        }
        $credentials = IntegrationSecretStore::read('payments.' . $provider . '.' . $mode);
        [$id, $password] = $provider === 'yookassa' ? ['shop_id', 'secret_key'] : ['terminal_key', 'password'];
        if (!$credentials && $mode === $envMode) {
            $credentials = [$id => getenv($env . strtoupper($id)), $password => getenv($env . strtoupper($password))];
        }
        $merchant = trim((string) ($credentials[$id] ?? ''));
        $secret = (string) ($credentials[$password] ?? '');
        return $provider === 'yookassa'
            ? new PaymentYookassa($merchant, $secret, $mode, $this->transport)
            : new PaymentTbank($merchant, $secret, $mode, $this->transport);
    }

    private function gatewayFor(array $payment): PaymentGateway {
        $gateway = $this->gateway($payment['provider'], $payment['mode']);
        if (!$gateway->configured() || !hash_equals($payment['profile_hash'], $gateway->profileHash())) {
            throw new \RuntimeException('Restore the original merchant profile to reconcile this payment.');
        }
        return $gateway;
    }

    public function providers(): array {
        $result = [];
        $installed = PaymentSchema::installed();
        foreach (['yookassa', 'tbank'] as $name) {
            $gateway = null;
            try {
                $gateway = $this->gateway($name);
            } catch (\Throwable) {
                // Keep the settings form usable when an environment flag or sealed credential needs repair.
            }
            $mode = $gateway?->mode ?? (SysClass::getOption('payments.' . $name . '.mode') === 'live' ? 'live' : 'test');
            $times = $installed && $gateway ? $this->db->getRow('SELECT MAX(verified_at) AS last_verified_at, MAX(notified_at) AS last_notification_at
                FROM ?n WHERE provider=?s AND mode=?s AND profile_hash=?s', PaymentSchema::PAYMENTS, $name, $mode, $gateway->profileHash()) : [];
            $result[$name] = ['enabled' => (string) SysClass::getOption('payments.' . $name . '.enabled') === '1',
                'configured' => $gateway?->configured() ?? false, 'mode' => $mode, 'supports_probe' => $name === 'yookassa',
                'last_verified_at' => $times['last_verified_at'] ?? null, 'last_notification_at' => $times['last_notification_at'] ?? null];
        }
        return $result;
    }

    public function testConnection(string $provider): array {
        return $this->gateway($provider)->testConnection();
    }

    public function listPayments(int $limit = 50, int $offset = 0, array $filters = []): array {
        $conditions = [];
        foreach (['id' => 'payment_id', 'provider' => 'provider', 'status' => 'status', 'mode' => 'mode'] as $key => $column) {
            if (isset($filters[$key]) && $filters[$key] !== '') {
                $conditions[] = $this->db->parse('?n = ?s', $column, (string) $filters[$key]);
            }
        }
        return $this->db->getAll('SELECT * FROM ?n WHERE ?p ORDER BY payment_id DESC LIMIT ?i OFFSET ?i',
            PaymentSchema::PAYMENTS, implode(' AND ', $conditions) ?: '1', max(1,min(200,$limit)), max(0,$offset));
    }

    public function getPayment(int $paymentId): ?array {
        return $this->db->getRow('SELECT *, TIMESTAMPDIFF(SECOND,dispatched_at,NOW()) AS dispatch_age FROM ?n WHERE payment_id=?i',
            PaymentSchema::PAYMENTS, $paymentId) ?: null;
    }

    public function history(int $paymentId): array {
        return ['events' => $this->db->getAll('SELECT * FROM ?n WHERE payment_id=?i ORDER BY event_id DESC', PaymentSchema::EVENTS, $paymentId),
            'refunds' => $this->db->getAll('SELECT * FROM ?n WHERE payment_id=?i ORDER BY refund_id DESC', PaymentSchema::REFUNDS, $paymentId)];
    }

    public function eventsAfter(int $eventId, int $limit = 100): array {
        return $this->db->getAll('SELECT e.*,p.mode,p.provider,p.object_type,p.object_id FROM ?n e JOIN ?n p ON p.payment_id=e.payment_id
            WHERE e.event_id>?i ORDER BY e.event_id LIMIT ?i', PaymentSchema::EVENTS, PaymentSchema::PAYMENTS, max(0,$eventId), max(1,min(500,$limit)));
    }

    private function event(int $paymentId, string $type, ?string $status = null, ?int $refundId = null): int {
        return $this->transaction(function () use ($paymentId, $type, $status, $refundId) {
            // Hold one InnoDB row lock through the outer commit so visible event IDs respect commit order.
            $this->db->query('INSERT INTO ?n (option_key,option_value) VALUES (?s,?s)
                ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)', Constants::GLOBAL_OPTIONS, 'payments.event_order', '1');
            $this->db->query('INSERT INTO ?n SET ?u', PaymentSchema::EVENTS, [
                'payment_id' => $paymentId, 'event_type' => $type, 'status' => $status, 'refund_id' => $refundId]);
            return (int) $this->db->insertId();
        });
    }

    private function transaction(callable $change): mixed {
        $result = ContentWriteTransaction::run(fn() => OperationResult::success($change()));
        if ($result->isFailure()) {
            throw new \RuntimeException('Could not commit payment ledger update.');
        }
        return $result->getData();
    }

    private function requireAutocommit(): void {
        if ($this->db->getOne('SELECT @@session.in_transaction') || !(int) $this->db->getOne('SELECT @@session.autocommit')) {
            throw new \LogicException('Call payment operations after committing the business transaction.');
        }
    }

    private function locked(int $paymentId, callable $work): array {
        $this->requireAutocommit();
        $key = hash('sha256', ENV_DB_NAME . '/' . PaymentSchema::PAYMENTS . '/' . $paymentId);
        if ((int) $this->db->getOne('SELECT GET_LOCK(?s, 5)', $key) !== 1) {
            throw new \RuntimeException('Another operation is processing this payment.');
        }
        try {
            $payment = $this->getPayment($paymentId) ?? throw new \OutOfBoundsException('Payment not found.');
            return $work($payment, $this->gatewayFor($payment));
        } finally {
            $this->db->getOne('SELECT RELEASE_LOCK(?s)', $key);
        }
    }

    private function requestHash(string $requestKey): string {
        if ($requestKey === '' || strlen($requestKey) > 160) {
            throw new \InvalidArgumentException('An idempotency key of 1 to 160 bytes is required.');
        }
        return hash('sha256', $requestKey);
    }

    private function sameSiteReturn(string $url): bool {
        $target = parse_url($url);
        $site = parse_url(ENV_URL_SITE);
        return filter_var($url, FILTER_VALIDATE_URL) && strlen($url) <= 2048 && !isset($target['user']) && !isset($target['pass'])
            && in_array($target['scheme'] ?? '', ['https','http'], true) && ($target['scheme'] ?? '') === ($site['scheme'] ?? '')
            && strtolower($target['host'] ?? '') === strtolower($site['host'] ?? '') && ($target['port'] ?? null) === ($site['port'] ?? null);
    }

    public function createPayment(string $provider, string $objectType, string $objectId, int $amountMinor, string $requestKey,
        string $description, string $returnUrl): array {
        $this->requireAutocommit();
        $key = $this->requestHash($requestKey);
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9._-]{0,63}$/D', $objectType) || trim($objectId) === '' || mb_strlen($objectId) > 128
            || $amountMinor < 1 || $amountMinor > 999999999999 || trim($description) === '' || mb_strlen($description) > 140 || !$this->sameSiteReturn($returnUrl)) {
            throw new \InvalidArgumentException('Invalid payment object, amount, description or same-site return URL.');
        }
        $input = hash('sha256', json_encode([$provider,$objectType,$objectId,$amountMinor,$description,$returnUrl], JSON_THROW_ON_ERROR));
        $paymentId = $this->db->getOne('SELECT payment_id FROM ?n WHERE request_hash=?s', PaymentSchema::PAYMENTS, $key);
        if (!$paymentId) {
            $gateway = $this->gateway($provider);
            if (!$gateway->configured() || (string) SysClass::getOption('payments.' . $provider . '.enabled') !== '1') {
                throw new \DomainException('Payment provider is unavailable for new payments.');
            }
            $data = ['reference' => bin2hex(random_bytes(16)), 'request_hash' => $key, 'input_hash' => $input, 'provider' => $provider,
                'mode' => $gateway->mode, 'profile_hash' => $gateway->profileHash(), 'object_type' => $objectType, 'object_id' => $objectId,
                'amount_minor' => $amountMinor, 'currency' => 'RUB', 'description' => $description, 'return_url' => $returnUrl];
            $this->db->query('INSERT INTO ?n SET ?u ON DUPLICATE KEY UPDATE payment_id=payment_id', PaymentSchema::PAYMENTS, $data);
            $paymentId = $this->db->getOne('SELECT payment_id FROM ?n WHERE request_hash=?s', PaymentSchema::PAYMENTS, $key);
        }
        return $this->locked((int) $paymentId, function (array $payment, PaymentGateway $gateway) use ($input): array {
            if (!hash_equals($payment['input_hash'], $input)) {
                throw new \DomainException('Idempotency key belongs to a different payment request.');
            }
            return $payment['status'] === 'creating' ? $this->dispatch($payment, $gateway) : $payment;
        });
    }

    private function dispatch(array $payment, PaymentGateway $gateway): array {
        $id = (int) $payment['payment_id'];
        $this->db->query('UPDATE ?n SET dispatched_at=COALESCE(dispatched_at,NOW()) WHERE payment_id=?i', PaymentSchema::PAYMENTS, $id);
        $this->event($id, 'payment.attempt');
        try {
            $snapshot = $gateway->create($payment);
        } catch (\Throwable $e) {
            $this->event($id, 'payment.reconcile_required');
            throw $e;
        }
        return $this->applyPayment($payment, $snapshot);
    }

    private function applyPayment(array $payment, array $snapshot, bool $notification = false): array {
        $id = (int) $payment['payment_id'];
        $status = $snapshot['status'];
        if (in_array($payment['status'], ['canceled','succeeded'], true) && $status !== $payment['status']) {
            throw new \UnexpectedValueException('Gateway changed a terminal payment state.');
        }
        $amount = (int) $snapshot['refunded_minor'];
        if ($amount < 0 || $amount > (int) $payment['amount_minor']) {
            throw new \UnexpectedValueException('Invalid refunded amount.');
        }
        $url = $snapshot['checkout_url'] ?? null;
        if ($url !== null && (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https')) {
            throw new \UnexpectedValueException('Invalid checkout URL from provider.');
        }
        $eventId = $this->transaction(function () use ($payment, $snapshot, $notification, $id, $status, $amount, $url) {
            $this->db->query('UPDATE ?n SET remote_id=?s,status=?s,refunded_minor=GREATEST(refunded_minor,?i),
                checkout_url=COALESCE(?s,checkout_url),verified_at=NOW(), reconcile_failed_at=NULL,
                notified_at=IF(?i=1,NOW(),notified_at) WHERE payment_id=?i',
                PaymentSchema::PAYMENTS, $snapshot['remote_id'], $status, $amount, $url, (int) $notification, $id);
            if ($payment['status'] !== $status) {
                return $this->event($id, 'payment.' . $status, $status);
            }
            if ($amount > (int) $payment['refunded_minor']) {
                $this->event($id, 'payment.refunded_amount', $status);
            }
            return null;
        });
        $result = $this->getPayment($id);
        if ($eventId && $status === 'succeeded') {
            try {
                Hook::run('payment.succeeded', $result, $eventId);
            } catch (\Throwable) {
                $this->event($id, 'payment.hook_failed', $status);
            }
        }
        return $result;
    }

    public function refresh(int $paymentId): array {
        return $this->locked($paymentId, function (array $payment, PaymentGateway $gateway): array {
            $updated = $this->applyPayment($payment, $gateway->fetch($payment));
            if ($gateway instanceof PaymentYookassa) {
                $refunds = $this->db->getAll('SELECT * FROM ?n WHERE payment_id=?i AND status=?s AND remote_id IS NOT NULL',
                    PaymentSchema::REFUNDS, $payment['payment_id'], 'pending');
                foreach ($refunds as $refund) {
                    $this->applyRefund($updated, $refund, $gateway->fetchRefund($updated, $refund['remote_id']));
                }
            }
            return $this->getPayment((int) $updated['payment_id']);
        });
    }

    public function reconciliationHealth(): array {
        $payments = $this->db->getRow("SELECT
            COUNT(CASE WHEN status='creating' AND created_at < NOW() - INTERVAL 30 MINUTE THEN 1 END) AS stale_creating,
            COUNT(CASE WHEN status='pending' AND COALESCE(verified_at,created_at) < NOW() - INTERVAL 1 DAY THEN 1 END) AS stale_pending,
            COUNT(CASE WHEN COALESCE(verified_at,created_at) < NOW() - INTERVAL 2 DAY AND reconcile_failed_at IS NOT NULL THEN 1 END) AS failed_old
            FROM ?n WHERE status IN ('creating','pending')", PaymentSchema::PAYMENTS);
        $refunds = $this->db->getRow("SELECT COUNT(*) AS stale_refunds,
            COUNT(CASE WHEN created_at < NOW() - INTERVAL 2 DAY AND reconcile_failed_at IS NOT NULL THEN 1 END) AS failed_old
            FROM ?n WHERE status='pending' AND created_at < NOW() - INTERVAL 1 HOUR", PaymentSchema::REFUNDS);
        return ['stale_creating' => (int) $payments['stale_creating'], 'stale_pending' => (int) $payments['stale_pending'],
            'stale_refunds' => (int) $refunds['stale_refunds'], 'failed_old' => (int) $payments['failed_old'] + (int) $refunds['failed_old']];
    }

    public function reconcileDue(int $limit = 4): array {
        $this->requireAutocommit();
        $limit = max(1, min(10, $limit));
        $rows = $this->db->getAll("SELECT * FROM (
            (SELECT 'payment' AS kind, payment_id, payment_id AS operation_id, reconcile_at FROM ?n
                WHERE status IN ('creating','pending') AND reconcile_at <= NOW() AND created_at <= NOW() - INTERVAL 5 MINUTE
                ORDER BY reconcile_at,payment_id LIMIT ?i)
            UNION ALL
            (SELECT 'refund' AS kind, payment_id, refund_id AS operation_id, reconcile_at FROM ?n
                WHERE status='pending' AND reconcile_at <= NOW() AND created_at <= NOW() - INTERVAL 5 MINUTE
                ORDER BY reconcile_at,refund_id LIMIT ?i)
            ) candidates ORDER BY reconcile_at,operation_id,kind LIMIT ?i",
            PaymentSchema::PAYMENTS, $limit, PaymentSchema::REFUNDS, $limit, $limit);
        $report = ['checked' => 0, 'settled' => 0, 'pending' => 0, 'failed' => 0, 'skipped' => 0, 'requests' => 0];
        $deadline = hrtime(true) + 25_000_000_000;
        $worker = new self(function ($url, $method, $body, $headers) use (&$report, $deadline) {
            if ($report['requests'] >= 8 || hrtime(true) >= $deadline) {
                throw new \LengthException('Reconciliation batch budget reached.');
            }
            ++$report['requests'];
            return $this->transport === null ? HTTPRequester::HTTPRequest($url, $method, $body, $headers, false)
                : ($this->transport)($url, $method, $body, $headers);
        });
        foreach ($rows as $row) {
            if ($report['requests'] >= 8 || hrtime(true) >= $deadline) {
                break;
            }
            $isRefund = $row['kind'] === 'refund';
            $table = $isRefund ? PaymentSchema::REFUNDS : PaymentSchema::PAYMENTS;
            $primaryKey = $isRefund ? 'refund_id' : 'payment_id';
            $id = (int) $row['operation_id'];
            // Claim before network I/O; a stopped worker becomes eligible again without another queue.
            $this->db->query('UPDATE ?n SET reconcile_at=TIMESTAMPADD(MINUTE,LEAST(360,5 * (1 << LEAST(reconcile_attempts,7))),NOW()),
                reconcile_attempts=LEAST(reconcile_attempts+1,1000)
                WHERE ?n=?i AND status IN (?a) AND reconcile_at<=NOW()', $table,$primaryKey,$id,
                $isRefund ? ['pending'] : ['creating','pending']);
            if (!$this->db->affectedRows()) {
                continue;
            }
            ++$report['checked'];
            try {
                $result = $worker->locked((int) $row['payment_id'], function ($payment,$gateway) use ($worker,$isRefund,$id) {
                    if (!$isRefund) {
                        if (!in_array($payment['status'], ['creating','pending'], true)) {
                            return $payment;
                        }
                        return $worker->applyPayment($payment, $gateway->fetch($payment));
                    }
                    $refund = $worker->refundById($id);
                    if ($refund['status'] !== 'pending') {
                        return $refund;
                    }
                    if ($refund['dispatched_at'] === null) {
                        throw new \DomainException('Refund was reserved but has not been dispatched.');
                    }
                    if ($gateway instanceof PaymentYookassa) {
                        $snapshot = $gateway->reconcileRefund($payment,$refund);
                    } else {
                        if ((int) $refund['dispatch_age'] >= 23 * 3600) {
                            $worker->applyPayment($payment,$gateway->fetch($payment));
                            throw new \DomainException('Verify the old refund with the merchant before retrying.');
                        }
                        // Cancel with the original ExternalRequestId resumes the already submitted bank operation.
                        $snapshot = $gateway->refund($payment,$refund);
                    }
                    if ($snapshot['status'] === 'succeeded') {
                        $worker->applyPayment($payment,$gateway->fetch($payment));
                    }
                    return $worker->applyRefund($payment,$refund,$snapshot);
                });
                ++$report[in_array($result['status'], ['succeeded','canceled'], true) ? 'settled' : 'pending'];
            } catch (\LengthException) {
                ++$report['skipped'];
                break;
            } catch (\Throwable) {
                ++$report['failed'];
                $this->db->query('UPDATE ?n SET reconcile_failed_at=NOW() WHERE ?n=?i AND status IN (?a)',
                    $table,$primaryKey,$id,$isRefund ? ['pending'] : ['creating','pending']);
            }
        }
        return $report;
    }

    public function refund(int $paymentId, int $amountMinor, string $requestKey): array {
        $key = $this->requestHash($requestKey);
        return $this->locked($paymentId, function (array $payment, PaymentGateway $gateway) use ($amountMinor,$key): array {
            $existing = $this->db->getOne('SELECT refund_id FROM ?n WHERE payment_id=?i AND request_hash=?s',
                PaymentSchema::REFUNDS, $payment['payment_id'], $key);
            if ($existing) {
                $refund = $this->refundById((int) $existing);
                if ($amountMinor !== (int) $refund['amount_minor']) {
                    throw new \DomainException('A refund idempotency key cannot change its amount.');
                }
                return $this->dispatchRefund($payment, $gateway, $refund);
            }
            if ($amountMinor <= 0 || $payment['status'] !== 'succeeded') {
                throw new \DomainException('A positive refund against a settled payment is required.');
            }
            $snapshot = $gateway->fetch($payment);
            $payment = $this->applyPayment($payment, $snapshot);
            $pending = (int) $this->db->getOne('SELECT COALESCE(SUM(amount_minor),0) FROM ?n WHERE payment_id=?i AND status=?s',
                PaymentSchema::REFUNDS, $payment['payment_id'], 'pending');
            if ($amountMinor > (int) $payment['amount_minor'] - (int) $payment['refunded_minor'] - $pending
                || ($snapshot['bank_status'] ?? '') === 'REFUNDING') {
                throw new \DomainException('Refund exceeds the unreserved balance.');
            }
            $id = $this->transaction(function () use ($payment,$key,$amountMinor) {
                $this->db->query('INSERT INTO ?n SET ?u', PaymentSchema::REFUNDS, ['payment_id' => $payment['payment_id'],
                    'request_hash' => $key, 'reference' => bin2hex(random_bytes(14)), 'amount_minor' => $amountMinor]);
                $id = (int) $this->db->insertId();
                $this->event((int) $payment['payment_id'], 'refund.reserved', 'pending', $id);
                return $id;
            });
            return $this->dispatchRefund($payment, $gateway, $this->refundById($id));
        });
    }

    private function refundById(int $refundId): array {
        return $this->db->getRow('SELECT *,TIMESTAMPDIFF(SECOND,dispatched_at,NOW()) AS dispatch_age FROM ?n WHERE refund_id=?i',
            PaymentSchema::REFUNDS, $refundId) ?: throw new \OutOfBoundsException('Refund not found.');
    }

    public function retryRefund(int $refundId): array {
        $paymentId = (int) $this->refundById($refundId)['payment_id'];
        return $this->locked($paymentId, fn($payment,$gateway) => $this->dispatchRefund($payment,$gateway,$this->refundById($refundId)));
    }

    private function dispatchRefund(array $payment, PaymentGateway $gateway, array $refund): array {
        if ($refund['status'] !== 'pending') {
            return $refund;
        }
        $id = (int) $refund['refund_id'];
        $this->db->query('UPDATE ?n SET dispatched_at=COALESCE(dispatched_at,NOW()) WHERE refund_id=?i', PaymentSchema::REFUNDS, $id);
        try {
            $snapshot = $gateway->refund($payment, $refund);
            $result = $this->applyRefund($payment, $refund, $snapshot);
        } catch (\Throwable $e) {
            $this->event((int) $payment['payment_id'], 'refund.reconcile_required', 'pending', $id);
            throw $e;
        }
        if ($snapshot['status'] === 'succeeded' && $gateway instanceof PaymentYookassa) {
            $this->applyPayment($payment, $gateway->fetch($payment));
        }
        return $result;
    }

    private function applyRefund(array $payment, array $refund, array $snapshot): array {
        $id = (int) $refund['refund_id'];
        $paymentId = (int) $payment['payment_id'];
        if ((!empty($refund['remote_id']) && $refund['remote_id'] !== $snapshot['remote_id'])
            || (int) $refund['amount_minor'] !== $snapshot['amount_minor']
            || ($refund['status'] !== 'pending' && $refund['status'] !== $snapshot['status'])) {
            throw new \UnexpectedValueException('Refund identity, amount or final state mismatch.');
        }
        $this->transaction(function () use ($paymentId,$refund,$id,$snapshot) {
            $this->db->query('UPDATE ?n SET remote_id=?s,status=?s,reconcile_failed_at=NULL WHERE refund_id=?i',
                PaymentSchema::REFUNDS, $snapshot['remote_id'], $snapshot['status'], $id);
            if ($refund['status'] !== $snapshot['status']) {
                $this->event($paymentId, 'refund.' . $snapshot['status'], $snapshot['status'], $id);
            }
            $settled = $this->db->getOne('SELECT COALESCE(SUM(amount_minor),0) FROM ?n WHERE payment_id=?i AND status=?s',
                PaymentSchema::REFUNDS, $paymentId, 'succeeded');
            $this->db->query('UPDATE ?n SET refunded_minor=GREATEST(refunded_minor,?i) WHERE payment_id=?i',
                PaymentSchema::PAYMENTS, max((int) $settled, (int) ($snapshot['total_refunded_minor'] ?? 0)), $paymentId);
        });
        return $this->refundById($id);
    }

    public function notify(string $provider, array $body): void {
        if (!in_array($provider, ['tbank','yookassa'], true)) {
            throw new \InvalidArgumentException('Unknown notification provider.');
        }
        $object = $body['object'] ?? [];
        $isRefund = $provider === 'yookassa' && ($body['event'] ?? '') === 'refund.succeeded';
        $ref = $provider === 'tbank' ? ($body['OrderId'] ?? null) : ($object['metadata']['ee_payment'] ?? null);
        $remote = $provider === 'tbank' ? ($body['PaymentId'] ?? null) : ($isRefund ? ($object['payment_id'] ?? null) : ($object['id'] ?? null));
        if (!is_scalar($remote) || !preg_match('/^[a-zA-Z0-9-]{1,128}$/D', (string) $remote) || ($ref !== null && !is_string($ref))) {
            throw new \InvalidArgumentException('Invalid notification identifiers.');
        }
        $rows = $this->db->getAll('SELECT payment_id FROM ?n WHERE provider=?s AND ?n=?s LIMIT 2',
            PaymentSchema::PAYMENTS, $provider, $ref ? 'reference' : 'remote_id', $ref ?: (string) $remote);
        if (!$rows) {
            return; // A merchant may also use this account for payments outside the framework.
        }
        if (count($rows) !== 1) {
            throw new \UnexpectedValueException('Ambiguous merchant payment.');
        }
        $this->locked((int) $rows[0]['payment_id'], function ($payment,$gateway) use ($body,$remote,$isRefund,$object): array {
            $gateway->verifyNotification($body);
            if (!empty($payment['remote_id']) && $payment['remote_id'] !== (string) $remote) {
                throw new \UnexpectedValueException('Notification references a different payment.');
            }
            $payment['remote_id'] = (string) $remote;
            $payment = $this->applyPayment($payment, $gateway->fetch($payment), true);
            if ($isRefund) {
                $refundId = $object['id'] ?? '';
                if (!is_string($refundId) || !preg_match('/^[a-zA-Z0-9-]{1,128}$/D', $refundId)) {
                    throw new \InvalidArgumentException('Invalid refund notification.');
                }
                $snapshot = $gateway->fetchRefund($payment, $refundId);
                $refund = $this->db->getRow('SELECT * FROM ?n WHERE payment_id=?i AND (remote_id=?s OR CONCAT(?s,reference)=?s) LIMIT 1',
                    PaymentSchema::REFUNDS, $payment['payment_id'], $refundId, 'EE ', $snapshot['description']);
                if ($refund) {
                    $this->applyRefund($payment,$refund,$snapshot);
                }
            }
            return $payment;
        });
    }
}
