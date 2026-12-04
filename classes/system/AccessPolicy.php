<?php

namespace classes\system;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent use one policy for menus and protected actions
final class AccessPolicy {
    public const ADMIN_ROLES = [Constants::ADMIN, Constants::MODERATOR, Constants::SYSTEM];

    public const CORE = [
        'catalog.groups.write' => [Constants::ADMIN],
        'auth.settings' => [Constants::ADMIN],
        'payments.settings' => [Constants::ADMIN],
        'payments.journal' => [Constants::ADMIN],
        'payments.reconcile' => [Constants::ADMIN],
        'payments.refund' => [Constants::ADMIN],
        'payments.lookup' => [Constants::MANAGER],
        'manager.workspace' => [Constants::MANAGER],
        'account.workspace' => [Constants::USER],
    ];

    public static function roles(string $capability): array {
        return self::CORE[$capability] ?? [];
    }

    public static function allowsRole(int $role, string $capability): bool {
        return in_array($role, self::roles($capability), true);
    }

    public static function landingPath(int $role): string {
        return match ($role) {
            Constants::ADMIN, Constants::MODERATOR, Constants::SYSTEM => '/admin',
            Constants::MANAGER => '/manager',
            Constants::USER => '/user',
            default => '/',
        };
    }

    public static function returnPath(mixed $requested, int $role): string {
        $default = self::landingPath($role);
        if (!is_string($requested) || strlen($requested) > 2048) {
            return $default;
        }
        $requested = trim($requested);
        if ($requested === '' || str_starts_with($requested, '//')
            || preg_match('/^[a-z][a-z0-9+.-]*:/i', $requested)
            || preg_match('/[\x00-\x20\x7f\\\\]/', $requested)) {
            return $default;
        }
        $normalized = '/' . ltrim($requested, '/');
        $url = parse_url($normalized);
        if ($url === false || empty($url['path'])) {
            return $default;
        }
        $path = rawurldecode($url['path']);
        if (str_starts_with($path, '//') || preg_match('/[\x00-\x20\x7f\\\\]/', $path)
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)) {
            return $default;
        }
        $area = strtolower(explode('/', ltrim($path, '/'), 2)[0]);
        $allowed = match ($area) {
            'admin' => in_array($role, self::ADMIN_ROLES, true),
            'manager' => self::allowsRole($role, 'manager.workspace'),
            'user' => self::allowsRole($role, 'account.workspace'),
            'login', 'show_login_form', 'logout', 'exit_login', 'auth', 'required_consents', 'activation', 'recovery_password', 'password_setup' => false,
            default => true,
        };
        return $allowed ? $normalized : $default;
    }

    public static function roleNames(): array {
        return [
            'admin' => Constants::ADMIN,
            'moderator' => Constants::MODERATOR,
            'manager' => Constants::MANAGER,
            'user' => Constants::USER,
        ];
    }
}
