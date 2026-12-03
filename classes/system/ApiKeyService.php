<?php

namespace classes\system;

use classes\plugins\SafeMySQL;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep each integration independently revocable
final class ApiKeyService {

    private const RAW_KEY_PREFIX = 'eeak_';
    private const SCHEMA_KEY_PREFIX = 'eeak_s_';
    public const CONTENT_WRITE = 'content:write';
    public const SCHEMA_READ = 'schema:read';
    private const SCOPE_COLUMN = "access_scope ENUM('content:write', 'schema:read') NOT NULL DEFAULT 'content:write'";

    public static function ensureInfrastructure(bool $force = false): void {
        if (!$force && self::tableExists(Constants::USERS_API_KEYS_TABLE)) {
            return;
        }

        $sql = "CREATE TABLE IF NOT EXISTS ?n (
            api_key_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            key_prefix VARCHAR(24) NOT NULL,
            key_hash CHAR(64) NOT NULL,
            label VARCHAR(255) NOT NULL DEFAULT 'Default API key',
            " . self::SCOPE_COLUMN . ",
            status ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            last_used_at DATETIME DEFAULT NULL,
            last_used_ip VARCHAR(45) DEFAULT NULL,
            revoked_at DATETIME DEFAULT NULL,
            PRIMARY KEY (api_key_id),
            UNIQUE KEY uq_user_api_keys_hash (key_hash),
            KEY idx_user_api_keys_user_status (user_id, status),
            KEY idx_user_api_keys_last_used (last_used_at),
            CONSTRAINT fk_user_api_keys_user FOREIGN KEY (user_id) REFERENCES ?n(user_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='API-ключи пользователей';";

        SafeMySQL::gi()->query($sql, Constants::USERS_API_KEYS_TABLE, Constants::USERS_TABLE);
        if ($force) {
            self::upgradeScopes();
        }
    }

    public static function hasScopeColumn(): bool {
        return (bool) SafeMySQL::gi()->getOne(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?s AND COLUMN_NAME = ?s',
            Constants::USERS_API_KEYS_TABLE,
            'access_scope'
        );
    }

    public static function upgradeScopes(): void {
        if (self::hasScopeColumn()) {
            return;
        }
        if (!self::tableExists(Constants::USERS_API_KEYS_TABLE)) {
            self::ensureInfrastructure();
            return;
        }
        try {
            SafeMySQL::gi()->query('ALTER TABLE ?n ADD COLUMN ' . self::SCOPE_COLUMN, Constants::USERS_API_KEYS_TABLE);
        } catch (\Throwable $e) {
            if (!self::hasScopeColumn()) {
                throw $e;
            }
        }
    }

    public static function generateForUser(int $userId, string $label = 'Default API key', string $scope = self::CONTENT_WRITE): array {
        self::ensureInfrastructure();

        $userId = max(0, $userId);
        if ($userId <= 0) {
            throw new \InvalidArgumentException('Invalid user ID for API key generation.');
        }

        if (!in_array($scope, [self::CONTENT_WRITE, self::SCHEMA_READ], true)) {
            throw new \InvalidArgumentException('Unknown API key scope.');
        }
        $hasScope = self::hasScopeColumn();
        if (!$hasScope && $scope === self::SCHEMA_READ) {
            throw new \LogicException('Run php inc/cli.php ops:upgrade --apply before issuing a schema key.');
        }
        $prefix = $scope === self::SCHEMA_READ ? self::SCHEMA_KEY_PREFIX : self::RAW_KEY_PREFIX;
        $rawKey = $prefix . bin2hex(random_bytes(24));
        $keyPrefix = substr($rawKey, 0, 16);
        $label = trim($label) !== '' ? trim($label) : 'Default API key';

        if (mb_strlen($label) > 255) {
            throw new \InvalidArgumentException('API key label is too long.');
        }
        $db = SafeMySQL::gi();
        $scopeColumn = $hasScope ? ', access_scope' : '';
        $scopeValue = $hasScope ? $db->parse(', ?s', $scope) : '';
        $db->query(
            "INSERT INTO ?n (user_id, key_prefix, key_hash, label$scopeColumn)
             SELECT user_id, ?s, ?s, ?s$scopeValue FROM ?n WHERE user_id = ?i AND user_role = ?i AND active = 2 AND deleted = 0",
            Constants::USERS_API_KEYS_TABLE,
            $keyPrefix,
            self::hashRawKey($rawKey),
            $label,
            Constants::USERS_TABLE,
            $userId,
            Constants::ADMIN
        );
        if ($db->affectedRows() !== 1) {
            throw new \DomainException('Only an active administrator can own a new API key.');
        }
        $apiKeyId = (int) $db->insertId();

        return [
            'api_key_id' => $apiKeyId,
            'api_key' => $rawKey,
            'key_prefix' => $keyPrefix,
            'label' => $label,
            'access_scope' => $scope,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ];
    }

    public static function revokeActiveKeysForUser(int $userId): int {
        self::ensureInfrastructure();

        SafeMySQL::gi()->query(
            'UPDATE ?n
             SET status = ?s, revoked_at = NOW()
             WHERE user_id = ?i AND status = ?s',
            Constants::USERS_API_KEYS_TABLE,
            'revoked',
            max(0, $userId),
            'active'
        );

        return (int) SafeMySQL::gi()->affectedRows();
    }

    public static function getActiveKeyMetaForUser(int $userId): ?array {
        return self::getActiveKeysForUser($userId)[0] ?? null;
    }

    public static function revokeForUser(int $userId, int $apiKeyId): bool {
        self::ensureInfrastructure();
        $db = SafeMySQL::gi();
        $db->query(
            "UPDATE ?n SET status = 'revoked', revoked_at = NOW() WHERE api_key_id = ?i AND user_id = ?i AND status = 'active'",
            Constants::USERS_API_KEYS_TABLE,
            $apiKeyId,
            $userId
        );
        return (bool) $db->affectedRows();
    }

    public static function getActiveKeysForUser(int $userId): array {
        self::ensureInfrastructure();
        $scope = self::hasScopeColumn() ? 'access_scope' : "'content:write' AS access_scope";
        return SafeMySQL::gi()->getAll(
            "SELECT api_key_id, user_id, key_prefix, label, $scope, status, created_at, updated_at, last_used_at, last_used_ip
             FROM ?n
             WHERE user_id = ?i AND status = ?s
             ORDER BY api_key_id DESC",
            Constants::USERS_API_KEYS_TABLE,
            max(0, $userId),
            'active'
        );
    }

    public static function resolveActiveKey(string $rawKey): ?array {
        self::ensureInfrastructure();

        $rawKey = trim($rawKey);
        if ($rawKey === '') {
            return null;
        }

        $expectedScope = str_starts_with($rawKey, self::SCHEMA_KEY_PREFIX) ? self::SCHEMA_READ : self::CONTENT_WRITE;
        $scope = self::hasScopeColumn() ? 'k.access_scope' : "'content:write' AS access_scope";
        $row = SafeMySQL::gi()->getRow(
            "SELECT k.api_key_id, k.user_id, k.key_prefix, k.label, $scope, k.status, k.created_at, k.updated_at, k.last_used_at, k.last_used_ip,
                    u.user_role, u.active, u.email, u.name
             FROM ?n k
             INNER JOIN ?n u ON u.user_id = k.user_id
             WHERE k.key_hash = ?s AND k.status = ?s AND u.deleted = 0
             LIMIT 1",
            Constants::USERS_API_KEYS_TABLE,
            Constants::USERS_TABLE,
            self::hashRawKey($rawKey),
            'active'
        );

        return is_array($row) && $row['access_scope'] === $expectedScope ? $row : null;
    }

    public static function touchKeyUsage(int $apiKeyId, ?string $ip = null): void {
        self::ensureInfrastructure();

        SafeMySQL::gi()->query(
            'UPDATE ?n SET last_used_at = NOW(), last_used_ip = ?s WHERE api_key_id = ?i',
            Constants::USERS_API_KEYS_TABLE,
            trim((string) $ip),
            max(0, $apiKeyId)
        );
    }

    public static function extractRequestApiKey(): string {
        $headers = [
            $_SERVER['HTTP_X_API_KEY'] ?? '',
            $_SERVER['HTTP_AUTHORIZATION'] ?? '',
            $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '',
        ];

        foreach ($headers as $header) {
            $header = trim((string) $header);
            if ($header === '') {
                continue;
            }
            if (stripos($header, 'Bearer ') === 0) {
                return trim(substr($header, 7));
            }
            if (stripos($header, 'ApiKey ') === 0) {
                return trim(substr($header, 7));
            }
            if (stripos($header, self::RAW_KEY_PREFIX) === 0) {
                return $header;
            }
        }

        return '';
    }

    private static function hashRawKey(string $rawKey): string {
        // Keep schema credentials outside the hash format accepted by earlier releases.
        return hash('sha256', str_starts_with($rawKey, self::SCHEMA_KEY_PREFIX) ? "schema:read\0" . $rawKey : $rawKey);
    }

    private static function tableExists(string $tableName): bool {
        return (bool) SafeMySQL::gi()->getOne(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?s',
            $tableName
        );
    }
}
