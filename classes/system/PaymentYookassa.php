<?php

namespace classes\system;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-finance 9112 | @ee-intent verify YooKassa payments and refunds against the merchant API
final class PaymentYookassa extends PaymentGateway {
    private function api(string $path, ?array $payload = null, ?string $key = null): array {
        $headers = ['Authorization: Basic ' . base64_encode($this->merchant . ':' . $this->secret)];
        if ($key !== null) {
            $headers[] = 'Idempotence-Key: ' . $key;
        }
        return $this->request('https://api.yookassa.ru/v3/' . $path, $payload === null ? 'GET' : 'POST', $payload, $headers);
    }

    public function testConnection(): array {
        $account = $this->api('me');
        $this->assertMatch((string) ($account['account_id'] ?? '') === $this->merchant
            && ($account['test'] ?? null) === ($this->mode === 'test'));
        return ['supported' => true, 'ok' => true, 'mode' => $this->mode];
    }

    private function toMinor(array $amount): int {
        $value = $amount['value'] ?? '';
        $this->assertMatch(($amount['currency'] ?? '') === 'RUB' && is_string($value)
            && preg_match('/^([0-9]{1,12})\.([0-9]{2})$/D', $value, $parts) === 1);
        return (int) $parts[1] * 100 + (int) $parts[2];
    }

    private function amount(int $minor): array {
        return ['value' => sprintf('%d.%02d', intdiv($minor, 100), $minor % 100), 'currency' => 'RUB'];
    }

    private function payment(array $row, array $remote): array {
        $this->assertMatch(is_string($remote['id'] ?? null) && preg_match('/^[a-zA-Z0-9-]{1,128}$/D', $remote['id']) === 1
            && (empty($row['remote_id']) || $row['remote_id'] === $remote['id'])
            && ($remote['metadata']['ee_payment'] ?? '') === $row['reference']
            && (string) ($remote['recipient']['account_id'] ?? '') === $this->merchant
            && ($remote['test'] ?? null) === ($this->mode === 'test')
            && $this->toMinor($remote['amount'] ?? []) === (int) $row['amount_minor']);
        $status = match ($remote['status'] ?? '') {
            'pending', 'waiting_for_capture' => 'pending',
            'succeeded' => 'succeeded',
            'canceled' => 'canceled',
            default => throw new \UnexpectedValueException('Unknown YooKassa payment state.'),
        };
        $this->assertMatch($status !== 'succeeded' || ($remote['paid'] ?? null) === true);
        return ['remote_id' => $remote['id'], 'status' => $status,
            'checkout_url' => $remote['confirmation']['confirmation_url'] ?? null,
            'refunded_minor' => isset($remote['refunded_amount']) ? $this->toMinor($remote['refunded_amount']) : 0];
    }

    public function create(array $payment): array {
        if (!empty($payment['dispatched_at']) && (int) $payment['dispatch_age'] >= 23 * 3600) {
            return $this->fetch($payment);
        }
        $this->checkRetryWindow($payment);
        $this->testConnection();
        $remote = $this->api('payments', [
            'amount' => $this->amount((int) $payment['amount_minor']), 'capture' => true,
            'confirmation' => ['type' => 'redirect', 'return_url' => $payment['return_url']],
            'metadata' => ['ee_payment' => $payment['reference']], 'description' => $payment['description'],
        ], $payment['reference']);
        return $this->payment($payment, $remote);
    }

    public function fetch(array $payment): array {
        if (empty($payment['remote_id'])) {
            $created = new \DateTimeImmutable($payment['created_at']);
            $remote = $this->findObject('payments', [
                'created_at.gte' => $created->modify('-1 day')->format(DATE_ATOM),
                'created_at.lte' => $created->modify('+2 days')->format(DATE_ATOM),
            ], fn($item) => ($item['metadata']['ee_payment'] ?? '') === $payment['reference']);
            return $this->payment($payment, $remote);
        }
        return $this->payment($payment, $this->api('payments/' . rawurlencode($payment['remote_id'])));
    }

    private function findObject(string $collection, array $query, callable $matches): array {
        $query['limit'] = 100;
        // Bound each admin request. A later authenticated webhook can also resolve the operation.
        for ($page = 0; $page < 10; $page++) {
            $list = $this->api($collection . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
            $this->assertMatch(is_array($list['items'] ?? null));
            foreach ($list['items'] as $item) {
                if (is_array($item) && $matches($item)) {
                    return $item;
                }
            }
            if (empty($list['next_cursor'])) {
                break;
            }
            $query['cursor'] = $list['next_cursor'];
        }
        throw new \RuntimeException('The operation has not been located during reconciliation.');
    }

    public function fetchRefund(array $payment, string $remoteId): array {
        $remote = $this->api('refunds/' . rawurlencode($remoteId));
        $this->assertMatch(($remote['id'] ?? '') === $remoteId);
        return $this->refundState($payment, $remote);
    }

    public function reconcileRefund(array $payment, array $refund): array {
        if (!empty($refund['remote_id'])) {
            return $this->fetchRefund($payment, $refund['remote_id']);
        }
        $remote = $this->findObject('refunds', ['payment_id' => $payment['remote_id']],
            fn($item) => ($item['description'] ?? '') === 'EE ' . $refund['reference']);
        return $this->refundState($payment, $remote);
    }

    private function refundState(array $payment, array $remote): array {
        $this->assertMatch(($remote['payment_id'] ?? '') === $payment['remote_id']
            && is_string($remote['id'] ?? null) && preg_match('/^[a-zA-Z0-9-]{1,128}$/D', $remote['id']) === 1
            && in_array($remote['status'] ?? '', ['pending','succeeded','canceled'], true));
        return ['remote_id' => $remote['id'], 'status' => $remote['status'], 'amount_minor' => $this->toMinor($remote['amount'] ?? []),
            'description' => (string) ($remote['description'] ?? '')];
    }

    public function refund(array $payment, array $refund): array {
        if (!empty($refund['remote_id']) || (!empty($refund['dispatched_at']) && (int) $refund['dispatch_age'] >= 23 * 3600)) {
            return $this->reconcileRefund($payment, $refund);
        }
        $this->checkRetryWindow($refund);
        $remote = $this->api('refunds', ['payment_id' => $payment['remote_id'],
            'amount' => $this->amount((int) $refund['amount_minor']), 'description' => 'EE ' . $refund['reference']], $refund['reference']);
        return $this->refundState($payment, $remote);
    }

    public function verifyNotification(array $body): void {
        $this->assertMatch(($body['type'] ?? '') === 'notification'
            && in_array($body['event'] ?? '', ['payment.succeeded','payment.canceled','payment.waiting_for_capture','refund.succeeded'], true));
        // The service reads the referenced object using merchant credentials before changing the ledger.
    }
}
