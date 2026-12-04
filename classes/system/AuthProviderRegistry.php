<?php

namespace classes\system;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep external login choices and private credentials separate
final class AuthProviderRegistry {

    public const NAMES = ['google' => 'Google', 'vk' => 'VK ID', 'yandex' => 'Яндекс ID'];

    private static array $records = [];

    public static function adapter(string $provider): ?AuthProviderInterface {
        return match ($provider) {
            'google' => new GoogleAuthProvider(),
            'vk' => new VkAuthProvider(),
            'yandex' => new YandexAuthProvider(),
            default => null,
        };
    }

    public static function enabled(string $provider): bool {
        if (!isset(self::NAMES[$provider])) {
            return false;
        }
        $value = SysClass::getOption('auth_provider_enabled_' . $provider);
        return $value === false || $value === null ? $provider === 'google' : $value === '1';
    }

    public static function active(string $provider): ?AuthProviderInterface {
        $adapter = self::adapter($provider);
        return $adapter && $adapter->isConfigured() && self::enabled($provider) ? $adapter : null;
    }

    public static function setEnabled(string $provider, bool $enabled): bool {
        $adapter = self::adapter($provider);
        if (!$adapter || ($enabled && !$adapter->isConfigured())) {
            return false;
        }
        return SysClass::setOption('auth_provider_enabled_' . $provider, $enabled ? '1' : '0');
    }

    public static function config(string $provider, string $field): string {
        if (!isset(self::NAMES[$provider]) || !in_array($field, ['client_id', 'client_secret', 'redirect_uri'], true)) {
            return '';
        }
        if ($field !== 'redirect_uri') {
            if (!array_key_exists($provider, self::$records)) {
                try {
                    self::$records[$provider] = IntegrationSecretStore::read('auth.' . $provider);
                } catch (\RuntimeException|\JsonException) {
                    self::$records[$provider] = null;
                }
            }
            if (self::$records[$provider] !== []) {
                return (string) (self::$records[$provider][$field] ?? '');
            }
        }
        $key = 'ENV_AUTH_' . strtoupper($provider . '_' . $field);
        $env = getenv($key);
        return trim($env !== false ? $env : (defined($key) ? (string) constant($key) : ''));
    }

    public static function saveCredentials(string $provider, string $clientId, string $secret): void {
        if (!isset(self::NAMES[$provider]) || $clientId === '' || ($provider !== 'vk' && $secret === '')) {
            throw new \InvalidArgumentException('Incomplete provider credentials.');
        }
        $record = ['client_id' => $clientId];
        if ($provider !== 'vk') {
            $record['client_secret'] = $secret;
        }
        IntegrationSecretStore::write('auth.' . $provider, $record);
        self::$records[$provider] = $record;
    }

    public static function callbackUrl(string $provider): string {
        $override = self::config($provider, 'redirect_uri');
        return $override !== '' ? $override : rtrim((string) ENV_URL_SITE, '/') . '/auth/' . $provider . '/callback';
    }
}
