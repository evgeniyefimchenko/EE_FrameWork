<?php

namespace classes\system;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-finance 9112 | @ee-intent reconcile bank notifications with the original order
final class PaymentTbank extends PaymentGateway {
    public function configured(): bool {
        // The bank's test host uses a regular terminal. DEMO terminals must never settle live orders.
        return parent::configured() && !str_ends_with(strtoupper($this->merchant), 'DEMO');
    }

    private function signature(array $data): string {
        unset($data['Token']);
        $data['Password'] = $this->secret;
        ksort($data, SORT_STRING);
        $values = '';
        foreach ($data as $value) {
            if (is_scalar($value)) {
                $values .= is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }
        return hash('sha256', $values);
    }

    private function api(string $method, array $data): array {
        $data['TerminalKey'] = $this->merchant;
        $data['Token'] = $this->signature($data);
        $base = $this->mode === 'test' ? 'https://rest-api-test.tinkoff.ru' : 'https://securepay.tinkoff.ru';
        $remote = $this->request($base . '/v2/' . $method, 'POST', $data, []);
        $this->assertMatch(($remote['Success'] ?? null) === true && (string) ($remote['ErrorCode'] ?? '') === '0'
            && ($remote['TerminalKey'] ?? '') === $this->merchant);
        return $remote;
    }

    private function payment(array $row, array $remote): array {
        $id = (string) ($remote['PaymentId'] ?? '');
        $this->assertMatch(ctype_digit($id) && strlen($id) <= 20 && ($remote['OrderId'] ?? '') === $row['reference']
            && (empty($row['remote_id']) || $row['remote_id'] === $id)
            && is_int($remote['Amount'] ?? null) && $remote['Amount'] >= 0);
        $bankStatus = $remote['Status'] ?? '';
        $status = match ($bankStatus) {
            'NEW','FORM_SHOWED','AUTHORIZING','3DS_CHECKING','3DS_CHECKED','AUTHORIZED','CONFIRMING','AUTH_FAIL','REVERSING' => 'pending',
            'CONFIRMED','REFUNDING','PARTIAL_REFUNDED','REFUNDED' => 'succeeded',
            'CANCELED','REVERSED','REJECTED','DEADLINE_EXPIRED' => 'canceled',
            default => throw new \UnexpectedValueException('Unknown T-Bank payment state.'),
        };
        $amount = (int) $row['amount_minor'];
        $refunded = 0;
        if (in_array($bankStatus, ['REFUNDING','PARTIAL_REFUNDED','REFUNDED'], true)) {
            $this->assertMatch($remote['Amount'] <= $amount);
            if ($bankStatus === 'REFUNDED') {
                $refunded = $amount;
            }
            if ($bankStatus === 'PARTIAL_REFUNDED') {
                $refunded = $amount - $remote['Amount'];
            }
        } else {
            $this->assertMatch($remote['Amount'] === $amount);
        }
        return ['remote_id' => $id, 'status' => $status, 'checkout_url' => $remote['PaymentURL'] ?? null,
            'refunded_minor' => $refunded, 'bank_status' => $bankStatus];
    }

    public function create(array $payment): array {
        if (!empty($payment['dispatched_at'])) {
            // Init may have completed before a connection broke. CheckOrder returns the existing attempt.
            return $this->fetch($payment);
        }
        $remote = $this->api('Init', [
            'OrderId' => $payment['reference'], 'Amount' => (int) $payment['amount_minor'], 'PayType' => 'O',
            'Description' => $payment['description'], 'NotificationURL' => rtrim(ENV_URL_SITE, '/') . '/payments/notify/tbank',
            'SuccessURL' => $payment['return_url'], 'FailURL' => $payment['return_url'],
        ]);
        return $this->payment($payment, $remote);
    }

    public function fetch(array $payment): array {
        $id = $payment['remote_id'] ?? '';
        if (empty($id)) {
            $order = $this->api('CheckOrder', ['OrderId' => $payment['reference']]);
            $this->assertMatch(($order['OrderId'] ?? '') === $payment['reference'] && is_array($order['Payments'] ?? null)
                && count($order['Payments']) === 1);
            $id = (string) ($order['Payments'][0]['PaymentId'] ?? '');
            $this->assertMatch(ctype_digit($id));
        }
        return $this->payment($payment, $this->api('GetState', ['PaymentId' => $id]));
    }

    public function refund(array $payment, array $refund): array {
        $remote = $this->api('Cancel', ['PaymentId' => $payment['remote_id'],
            'Amount' => (int) $refund['amount_minor'], 'ExternalRequestId' => $refund['reference']]);
        $this->assertMatch((string) ($remote['PaymentId'] ?? '') === $payment['remote_id']
            && ($remote['OrderId'] ?? '') === $payment['reference']);
        $status = match ($remote['Status'] ?? '') {
            'REFUNDING' => 'pending',
            'PARTIAL_REFUNDED', 'REFUNDED' => 'succeeded',
            default => throw new \UnexpectedValueException('Unconfirmed T-Bank refund.'),
        };
        if ($status === 'succeeded') {
            $this->assertMatch(is_int($remote['OriginalAmount'] ?? null) && is_int($remote['NewAmount'] ?? null)
                && $remote['OriginalAmount'] <= (int) $payment['amount_minor'] && $remote['NewAmount'] >= 0
                && $remote['OriginalAmount'] - $remote['NewAmount'] === (int) $refund['amount_minor']);
        }
        return ['remote_id' => $refund['reference'], 'status' => $status, 'amount_minor' => (int) $refund['amount_minor'],
            'total_refunded_minor' => $status === 'succeeded' ? (int) $payment['amount_minor'] - $remote['NewAmount'] : 0];
    }

    public function verifyNotification(array $body): void {
        $this->assertMatch(($body['TerminalKey'] ?? '') === $this->merchant && is_string($body['Token'] ?? null)
            && hash_equals($this->signature($body), $body['Token']));
    }
}
