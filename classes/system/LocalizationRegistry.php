<?php

namespace classes\system;

// @ee-align 257 | @ee-flow 11>3>8
final class LocalizationRegistry {
    public const SCOPES = ['public', 'account', 'manager', 'admin'];

    public static function get(): array {
        static $registry = null;
        if ($registry !== null) {
            return $registry;
        }

        $packages = require ENV_SITE_PATH . 'inc/localization.php';
        $customPath = ENV_CUSTOM_PATH . 'localization.php';
        $custom = is_file($customPath) ? require $customPath : [];
        if (!is_array($custom) || !is_array($custom['namespaces'] ?? []) || !is_array($custom['packages'] ?? [])) {
            throw new \UnexpectedValueException('Invalid localization registry.');
        }
        $namespaces = $custom['namespaces'] ?? [];
        foreach ($namespaces as $namespace => $module) {
            if (!self::validName($namespace) || in_array($namespace, ['sys', 'legacy', 'env'], true)
                || ($module !== null && !self::validName($module))) {
                throw new \UnexpectedValueException('Invalid localization namespace or module: ' . $namespace);
            }
        }
        foreach ($custom['packages'] ?? [] as $name => $package) {
            if (!self::validName($name) || isset($packages[$name]) || !is_array($package)
                || !in_array($package['scope'] ?? null, self::SCOPES, true)
                || (array_key_exists('keys', $package) && !is_array($package['keys']))) {
                throw new \UnexpectedValueException('Invalid or reserved localization package: ' . $name);
            }
            $packages[$name] = $package;
        }
        return $registry = ['namespaces' => $namespaces, 'packages' => $packages];
    }

    public static function package(string $name): ?array {
        static $resolved = [];
        if (isset($resolved[$name])) {
            return $resolved[$name];
        }
        $definition = self::get()['packages'][$name] ?? null;
        if ($definition === null) {
            return null;
        }
        if (!array_key_exists('keys', $definition)) {
            $file = ENV_CUSTOM_PATH . 'langs/client/' . $name . '.php';
            $definition['keys'] = is_file($file) ? require $file : null;
        }
        if (!is_array($definition['keys'])) {
            throw new \UnexpectedValueException('Invalid key list for localization package: ' . $name);
        }
        foreach ($definition['keys'] as $key) {
            if (!is_string($key) || !preg_match('/\A[a-z][a-z0-9_-]*\.[a-z0-9_.-]+\z/', $key)) {
                throw new \UnexpectedValueException('Invalid client translation key in package: ' . $name);
            }
        }
        if ($definition['scope'] === 'public') {
            self::assertNoRestrictedCoreKeys($name, $definition['keys']);
        }
        return $resolved[$name] = $definition;
    }

    private static function assertNoRestrictedCoreKeys(string $name, array $keys): void {
        static $restricted = null;
        if ($restricted === null) {
            $restricted = [];
            foreach (require ENV_SITE_PATH . 'inc/localization.php' as $package) {
                if ($package['scope'] !== 'public') {
                    $restricted += array_fill_keys($package['keys'], true);
                }
            }
        }
        if (array_intersect_key(array_fill_keys($keys, true), $restricted) !== []) {
            throw new \UnexpectedValueException('Restricted core translation in public package: ' . $name);
        }
    }

    public static function assertPackageScopes(): void {
        $audiences = [];
        foreach (array_keys(self::get()['packages']) as $name) {
            $package = self::package($name);
            $public = $package['scope'] === 'public';
            foreach ($package['keys'] as $key) {
                if (isset($audiences[$key]) && $audiences[$key] !== $public) {
                    throw new \UnexpectedValueException('Conflicting public and restricted translation: ' . $key);
                }
                $audiences[$key] = $public;
            }
        }
    }

    private static function validName(mixed $name): bool {
        return is_string($name) && preg_match('/\A[a-z][a-z0-9_-]{0,62}\z/', $name) === 1;
    }
}
