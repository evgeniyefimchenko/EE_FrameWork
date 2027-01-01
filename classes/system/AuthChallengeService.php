<?php
// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep operation receipts out of authentication token handling

namespace classes\system;

use classes\plugins\SafeMySQL;

class AuthChallengeService {

    public static function createChallenge(?int $userId, string $purpose, array $payload = [], ?int $ttlSeconds = null): array {
        AuthService::ensureInfrastructure();

        $purpose = self::normalizePurpose($purpose);
        if ($purpose === '' || $purpose === RegistrationOperation::PURPOSE) {
            throw new \InvalidArgumentException('Challenge purpose is required');
        }

        if ($userId !== null && $userId > 0) {
            self::invalidateUserChallenges($userId, [$purpose]);
        }

        return self::insertChallenge($userId, $purpose, $payload, $ttlSeconds);
    }

    /** Caller owns a new or locked pending user. Rotate earlier links only after transport acceptance. */
    public static function issueActivation(int $userId, string $email): array {
        return self::insertChallenge($userId, 'activation', ['email' => $email], (int) ENV_TIME_ACTIVATION);
    }

    public static function finishActivationResend(int $userId, int $challengeId, bool $accepted): void {
        // Never retire a newer attempt if the first mail transport was slow.
        $comparison = $accepted ? '<' : '=';
        SafeMySQL::gi()->query(
            "UPDATE ?n SET consumed_at = NOW() WHERE user_id = ?i AND purpose = ?s
             AND challenge_id $comparison ?i AND consumed_at IS NULL",
            Constants::USERS_AUTH_CHALLENGES_TABLE, $userId, 'activation', $challengeId
        );
    }

    private static function insertChallenge(?int $userId, string $purpose, array $payload, ?int $ttlSeconds): array {
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $ttlSeconds = $ttlSeconds ?? self::getDefaultTtl($purpose);
        $expiresAt = date('Y-m-d H:i:s', time() + $ttlSeconds);
        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE);

        $sql = 'INSERT INTO ?n SET user_id = ?i, purpose = ?s, token_hash = ?s, payload_json = ?s, expires_at = ?s';
        SafeMySQL::gi()->query(
            $sql,
            Constants::USERS_AUTH_CHALLENGES_TABLE,
            $userId ?: null,
            $purpose,
            $tokenHash,
            $payloadJson === false ? '{}' : $payloadJson,
            $expiresAt
        );

        return [
            'challenge_id' => (int) SafeMySQL::gi()->insertId(),
            'token' => $token,
            'purpose' => $purpose,
            'expires_at' => $expiresAt,
        ];
    }

    public static function getPendingChallengeByToken(string $purpose, string $token): ?array {
        AuthService::ensureInfrastructure();

        $purpose = self::normalizePurpose($purpose);
        $token = trim($token);
        if ($purpose === '' || $purpose === RegistrationOperation::PURPOSE || $token === '') {
            return null;
        }

        $sql = 'SELECT * FROM ?n
            WHERE purpose = ?s
              AND token_hash = ?s
              AND consumed_at IS NULL
              AND expires_at > NOW()
            LIMIT 1';
        $row = SafeMySQL::gi()->getRow(
            $sql,
            Constants::USERS_AUTH_CHALLENGES_TABLE,
            $purpose,
            hash('sha256', $token)
        );

        if (!is_array($row)) {
            return null;
        }

        $row['payload_json'] = AuthService::decodeJsonPayload($row['payload_json'] ?? '{}');
        return $row;
    }

    public static function consumeChallenge(string $purpose, string $token, array $expectedPayload = []): ?array {
        $challenge = self::getPendingChallengeByToken($purpose, $token);
        if (!$challenge) {
            return null;
        }

        foreach ($expectedPayload as $key => $expected) {
            $stored = $challenge['payload_json'][$key] ?? null;
            if (!is_string($stored) || !is_string($expected) || !hash_equals($stored, $expected)) {
                return null;
            }
        }

        $sql = 'UPDATE ?n SET consumed_at = NOW() WHERE challenge_id = ?i AND consumed_at IS NULL AND expires_at > NOW()';
        SafeMySQL::gi()->query($sql, Constants::USERS_AUTH_CHALLENGES_TABLE, (int) $challenge['challenge_id']);
        if (SafeMySQL::gi()->affectedRows() <= 0) {
            return null;
        }

        return $challenge;
    }

    public static function invalidateUserChallenges(int $userId, array $purposes = []): void {
        AuthService::ensureInfrastructure();

        if ($userId <= 0) {
            return;
        }

        if ($purposes) {
            $purposes = array_values(array_diff(array_map([self::class, 'normalizePurpose'], $purposes),
                ['', RegistrationOperation::PURPOSE]));
            if (!$purposes) {
                return;
            }
            $sql = 'UPDATE ?n SET consumed_at = NOW()
                WHERE user_id = ?i
                  AND consumed_at IS NULL
                  AND purpose IN (?a)';
            SafeMySQL::gi()->query($sql, Constants::USERS_AUTH_CHALLENGES_TABLE, $userId, $purposes);
            return;
        }

        $sql = 'UPDATE ?n SET consumed_at = NOW()
            WHERE user_id = ?i
              AND consumed_at IS NULL AND purpose <> ?s';
        SafeMySQL::gi()->query($sql, Constants::USERS_AUTH_CHALLENGES_TABLE, $userId, RegistrationOperation::PURPOSE);
    }

    public static function getDefaultTtl(string $purpose): int {
        return match (self::normalizePurpose($purpose)) {
            'activation' => (int) ENV_TIME_ACTIVATION,
            'recovery' => 3600,
            'password_setup' => 86400,
            'account_linking' => 3600,
            'oauth_state' => 900,
            default => 3600,
        };
    }

    private static function normalizePurpose(string $purpose): string {
        return strtolower(trim($purpose));
    }
}
