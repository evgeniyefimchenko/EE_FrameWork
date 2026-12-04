<?php

namespace classes\system;

use classes\plugins\HTTPRequester;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-finance 9112 | @ee-intent use fixed merchant endpoints and server-side verification
abstract class PaymentGateway {
    public function __construct(
        protected readonly string $merchant,
        protected readonly string $secret,
        public readonly string $mode,
        private readonly ?\Closure $transport = null,
    ) {}

    abstract public function create(array $payment): array;
    abstract public function fetch(array $payment): array;
    abstract public function refund(array $payment, array $refund): array;
    abstract public function verifyNotification(array $body): void;

    public function configured(): bool {
        return $this->merchant !== '' && $this->secret !== '';
    }

    public function profileHash(): string {
        return hash('sha256', $this->merchant);
    }

    public function testConnection(): array {
        return ['supported' => false, 'ok' => null, 'mode' => $this->mode];
    }

    protected function request(string $url, string $method, ?array $payload, array $headers): array {
        if (!$this->configured()) {
            throw new \RuntimeException('Payment provider credentials are unavailable.');
        }
        $headers[] = 'Accept: application/json';
        $headers[] = 'Content-Type: application/json';
        $body = $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response = $this->transport === null
            ? HTTPRequester::HTTPRequest($url, $method, $body, $headers, false)
            : ($this->transport)($url, $method, $body, $headers);
        $decoded = json_decode($response, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (!is_array($decoded)) {
            throw new \UnexpectedValueException('Invalid payment gateway response.');
        }
        return $decoded;
    }

    protected function assertMatch(bool $matches): void {
        if (!$matches) {
            throw new \UnexpectedValueException('Payment gateway response does not match the recorded operation.');
        }
    }

    protected function checkRetryWindow(array $operation): void {
        if (!empty($operation['dispatched_at']) && (int) $operation['dispatch_age'] >= 23 * 3600) {
            throw new \RuntimeException('The idempotency window expired. Reconcile this operation before retrying.');
        }
    }
}
