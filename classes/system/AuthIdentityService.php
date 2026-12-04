<?php

namespace classes\system;

use classes\plugins\SafeMySQL;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent preserve identity ownership
class AuthIdentityService {

    public static function findIdentity(string $provider, string $providerUserId): ?array {
        AuthService::ensureInfrastructure();

        $provider = strtolower(trim($provider));
        $providerUserId = trim($providerUserId);
        if ($provider === '' || $providerUserId === '') {
            return null;
        }

        $sql = 'SELECT * FROM ?n WHERE provider = ?s AND provider_user_id = ?s LIMIT 1';
        $row = SafeMySQL::gi()->getRow($sql, Constants::USERS_AUTH_IDENTITIES_TABLE, $provider, $providerUserId);

        return is_array($row) ? $row : null;
    }

    public static function getUserByIdentity(string $provider, string $providerUserId): ?array {
        AuthService::ensureInfrastructure();

        $sql = 'SELECT u.* 
            FROM ?n AS i
            INNER JOIN ?n AS u ON u.user_id = i.user_id
            WHERE i.provider = ?s AND i.provider_user_id = ?s
            LIMIT 1';
        $row = SafeMySQL::gi()->getRow(
            $sql,
            Constants::USERS_AUTH_IDENTITIES_TABLE,
            Constants::USERS_TABLE,
            strtolower(trim($provider)),
            trim($providerUserId)
        );

        return is_array($row) ? $row : null;
    }

    public static function getIdentitiesForUser(int $userId): array {
        AuthService::ensureInfrastructure();

        if ($userId <= 0) {
            return [];
        }

        $sql = 'SELECT identity_id, provider, provider_user_id, provider_email, provider_email_verified, linked_at, last_login_at
            FROM ?n
            WHERE user_id = ?i
            ORDER BY provider ASC, identity_id ASC';

        return SafeMySQL::gi()->getAll($sql, Constants::USERS_AUTH_IDENTITIES_TABLE, $userId) ?: [];
    }

    public static function upsertIdentity(int $userId, string $provider, array $identity): int {
        AuthService::ensureInfrastructure();

        if ($userId <= 0) {
            throw new \InvalidArgumentException('User ID is required for identity linking');
        }

        $provider = strtolower(trim($provider));
        $providerUserId = trim((string) ($identity['provider_user_id'] ?? ''));
        if ($provider === '' || $providerUserId === '') {
            throw new \InvalidArgumentException('Provider identity is incomplete');
        }

        $email = trim((string) ($identity['provider_email'] ?? ''));
        $now = date('Y-m-d H:i:s');
        $payload = [
            'user_id' => $userId,
            'provider' => $provider,
            'provider_user_id' => $providerUserId,
            'provider_email' => $email,
            'provider_email_verified' => $email !== '' && !empty($identity['provider_email_verified']) ? 1 : 0,
            'payload_json' => json_encode([
                'name' => is_string($identity['name'] ?? null) ? $identity['name'] : '',
                'avatar' => is_string($identity['avatar'] ?? null) ? $identity['avatar'] : '',
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'linked_at' => $now,
            'last_login_at' => $now,
        ];

        $db = SafeMySQL::gi();
        $sql = "INSERT INTO ?n SET ?u ON DUPLICATE KEY UPDATE
            provider_email = IF(user_id = VALUES(user_id) AND VALUES(provider_email) <> '', VALUES(provider_email), provider_email),
            provider_email_verified = IF(user_id = VALUES(user_id) AND VALUES(provider_email) <> '', VALUES(provider_email_verified), provider_email_verified),
            payload_json = IF(user_id = VALUES(user_id), VALUES(payload_json), payload_json),
            last_login_at = IF(user_id = VALUES(user_id), VALUES(last_login_at), last_login_at)";
        $db->query($sql, Constants::USERS_AUTH_IDENTITIES_TABLE, $payload);

        $identityId = $db->getOne(
            'SELECT identity_id FROM ?n WHERE provider = ?s AND provider_user_id = ?s AND user_id = ?i',
            Constants::USERS_AUTH_IDENTITIES_TABLE,
            $provider,
            $providerUserId,
            $userId
        );
        if (!$identityId) {
            throw new \DomainException('Provider identity is already linked to another user.');
        }

        return (int) $identityId;
    }
}
