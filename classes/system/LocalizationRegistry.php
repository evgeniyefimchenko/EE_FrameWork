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
        $coreScopes = [];
        foreach ($packages as $package) {
            foreach ($package['keys'] as $key) {
                $coreScopes[$key] = $package['scope'];
            }
        }
        foreach ($custom['packages'] ?? [] as $name => $package) {
            if (!self::validName($name) || isset($packages[$name]) || !is_array($package)
                || !in_array($package['scope'] ?? null, self::SCOPES, true)
                || !is_array($package['keys'] ?? null)) {
                throw new \UnexpectedValueException('Invalid or reserved localization package: ' . $name);
            }
            foreach ($package['keys'] as $key) {
                if (!is_string($key) || !preg_match('/\A[a-z][a-z0-9_-]*\.[a-z0-9_.-]+\z/', $key)
                    || (isset($coreScopes[$key]) && $coreScopes[$key] !== 'public' && $package['scope'] === 'public')) {
                    throw new \UnexpectedValueException('Invalid or restricted client translation in package: ' . $name);
                }
            }
            $packages[$name] = $package;
        }

        // A key allowed for a restricted package cannot also be declared public.
        // Shipped legacy keys are audited separately and may appear in multiple core packages.
        $audiences = [];
        foreach ($custom['packages'] ?? [] as $name => $package) {
            $public = $package['scope'] === 'public';
            foreach ($package['keys'] as $key) {
                if (isset($audiences[$key]) && $audiences[$key] !== $public) {
                    throw new \UnexpectedValueException('Conflicting public and restricted translation: ' . $key);
                }
                $audiences[$key] = $public;
            }
        }
        return $registry = ['namespaces' => $namespaces, 'packages' => $packages];
    }

    private static function validName(mixed $name): bool {
        return is_string($name) && preg_match('/\A[a-z][a-z0-9_-]{0,62}\z/', $name) === 1;
    }
}
