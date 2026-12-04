<?php

namespace classes\system;

use classes\plugins\SafeMySQL;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep integration credentials outside content and logs
final class IntegrationSecretStore {
    public static function isAvailable(): bool {
        return function_exists('openssl_encrypt') && function_exists('openssl_decrypt')
            && defined('ENV_SECRET_KEY') && strlen((string) ENV_SECRET_KEY) >= 32;
    }

    public static function read(string $key): array {
        $option = self::option($key);
        $encoded = SysClass::getOption($option);
        if ($encoded === null || $encoded === false) {
            return [];
        }
        $master = self::masterKey();
        $blob = base64_decode((string) $encoded, true);
        if ($blob === false || strlen($blob) <= 29 || $blob[0] !== "1") {
            throw new \RuntimeException('Invalid integration credential record.');
        }
        $json = openssl_decrypt(substr($blob, 29), 'aes-256-gcm', $master, OPENSSL_RAW_DATA, substr($blob, 1, 12), substr($blob, 13, 16), $option);
        if ($json === false) {
            throw new \RuntimeException('Could not decrypt integration credentials.');
        }
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function write(string $key, array $credentials): void {
        $option = self::option($key);
        $iv = random_bytes(12);
        $json = json_encode($credentials, JSON_THROW_ON_ERROR);
        $cipher = openssl_encrypt($json, 'aes-256-gcm', self::masterKey(), OPENSSL_RAW_DATA, $iv, $tag, $option);
        if ($cipher === false) {
            throw new \RuntimeException('Could not encrypt integration credentials.');
        }
        SafeMySQL::gi()->query(
            'INSERT INTO ?n (option_key, option_value) VALUES (?s, ?s)
             ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), updated_at = NOW()',
            Constants::GLOBAL_OPTIONS,
            $option,
            base64_encode('1' . $iv . $tag . $cipher)
        );
    }

    private static function masterKey(): string {
        if (!self::isAvailable()) {
            throw new \RuntimeException('Integration credential storage is unavailable.');
        }
        return hash_hmac('sha256', 'ee.integration-secrets.v1', (string) ENV_SECRET_KEY, true);
    }

    private static function option(string $key): string {
        if (!preg_match('/^[a-z][a-z0-9._]{0,80}$/D', $key)) {
            throw new \InvalidArgumentException('Invalid integration credential key.');
        }
        return 'integration.secret.' . $key;
    }
}
