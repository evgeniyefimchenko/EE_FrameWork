<?php
// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent serialize registration retries without granting account access

namespace classes\system;

use classes\plugins\SafeMySQL;

/** Short-lived receipts share challenge storage but never authorize a login. */
final class RegistrationOperation {
    public const PURPOSE = 'registration_operation';
    public const TTL = 1800;

    private function __construct(
        private int $id,
        private array $payload,
        public readonly bool $completed
    ) {}

    private static function binding(string $channel, string $context): string {
        if (!preg_match('/^[a-zA-Z0-9._-]{1,64}$/D', $channel) || trim($context) === '') {
            throw new \InvalidArgumentException('Registration requires a channel and client context');
        }
        return hash('sha256', $channel . "\0" . $context);
    }

    public static function issue(string $channel, string $context): string {
        $binding = self::binding($channel, $context);
        $key = bin2hex(random_bytes(32));
        $db = SafeMySQL::gi();
        // Keep cleanup bounded even when visitors abandon the form.
        if (random_int(1, 32) === 1) {
            $db->query('DELETE FROM ?n WHERE purpose = ?s AND expires_at <= NOW() ORDER BY expires_at LIMIT 64',
                Constants::USERS_AUTH_CHALLENGES_TABLE, self::PURPOSE);
        }
        $db->query('INSERT INTO ?n SET purpose = ?s, token_hash = ?s, payload_json = ?s,
                    expires_at = DATE_ADD(NOW(), INTERVAL ?i SECOND)',
            Constants::USERS_AUTH_CHALLENGES_TABLE, self::PURPOSE, hash('sha256', $key),
            json_encode(['binding' => $binding], JSON_THROW_ON_ERROR), self::TTL);
        return $key;
    }

    // Resolve before BEGIN. A prior consistent read inside the transaction would
    // freeze a stale snapshot while another request commits this operation.
    public static function locate(string $key): int {
        if (!preg_match('/^[a-f0-9]{64}$/D', $key)) {
            return 0;
        }
        return (int) SafeMySQL::gi()->getOne('SELECT challenge_id FROM ?n WHERE token_hash = ?s AND purpose = ?s',
            Constants::USERS_AUTH_CHALLENGES_TABLE, hash('sha256', $key), self::PURPOSE);
    }

    /** Hold only the primary record through COMMIT so activation can insert into the token index. */
    public static function lock(int $id, string $key, string $channel, string $context): ?self {
        if (!$id || trim($context) === '') {
            return null;
        }
        $hash = hash('sha256', $key);
        $row = SafeMySQL::gi()->getRow(
            'SELECT challenge_id, token_hash, purpose, payload_json, consumed_at FROM ?n
             WHERE challenge_id = ?i AND expires_at > NOW() FOR UPDATE',
            Constants::USERS_AUTH_CHALLENGES_TABLE, $id
        );
        if (!$row || $row['purpose'] !== self::PURPOSE || !hash_equals($row['token_hash'], $hash)) {
            return null;
        }
        $payload = AuthService::decodeJsonPayload($row['payload_json']);
        if (!hash_equals((string) ($payload['binding'] ?? ''), self::binding($channel, $context))) {
            return null;
        }
        return new self((int) $row['challenge_id'], $payload, $row['consumed_at'] !== null);
    }

    public function matches(string $fingerprint): bool {
        return hash_equals((string) ($this->payload['input'] ?? ''), $fingerprint);
    }

    public function requiresActivation(): bool {
        return $this->payload['activation'];
    }

    public function mail(): string {
        return $this->payload['mail'];
    }

    public function complete(int $userId, string $fingerprint, bool $activation): void {
        $this->payload += [
            'input' => $fingerprint,
            'activation' => $activation,
            'mail' => $activation ? 'unknown' : 'not_required',
        ];
        $db = SafeMySQL::gi();
        $db->query('UPDATE ?n SET user_id = ?i, consumed_at = NOW(), payload_json = ?s
                    WHERE challenge_id = ?i AND consumed_at IS NULL AND expires_at > NOW()',
            Constants::USERS_AUTH_CHALLENGES_TABLE, $userId, json_encode($this->payload, JSON_THROW_ON_ERROR), $this->id);
        if ($db->affectedRows() !== 1) {
            throw new \RuntimeException('Registration operation expired');
        }
    }

    /** Best effort after COMMIT. A late outcome must not replace a more recent resend. */
    public static function recordMail(int $userId, int $challengeId, string $mail): void {
        SafeMySQL::gi()->query(
            "UPDATE ?n SET payload_json = JSON_SET(payload_json, '$.mail', ?s, '$.attempt', ?i)
             WHERE user_id = ?i AND purpose = ?s AND consumed_at IS NOT NULL AND expires_at > NOW()
             AND COALESCE(JSON_VALUE(payload_json, '$.attempt'), 0) < ?i",
            Constants::USERS_AUTH_CHALLENGES_TABLE, $mail, $challengeId, $userId, self::PURPOSE, $challengeId
        );
    }
}
