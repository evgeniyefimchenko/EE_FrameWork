<?php

namespace classes\system;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent use one policy for menus and protected actions
final class AccessPolicy {
    public const CORE = [
        'catalog.groups.write' => [Constants::ADMIN],
        'auth.settings' => [Constants::ADMIN],
        'payments.settings' => [Constants::ADMIN],
        'payments.journal' => [Constants::ADMIN],
        'payments.reconcile' => [Constants::ADMIN],
        'payments.refund' => [Constants::ADMIN],
        'payments.lookup' => [Constants::MANAGER],
        'manager.workspace' => [Constants::MANAGER],
    ];

    public static function roles(string $capability): array {
        return self::CORE[$capability] ?? [];
    }

    public static function allowsRole(int $role, string $capability): bool {
        return in_array($role, self::roles($capability), true);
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
