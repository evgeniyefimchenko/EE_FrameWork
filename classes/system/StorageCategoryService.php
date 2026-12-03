<?php

namespace classes\system;

use classes\plugins\SafeMySQL;

/** @ee-align 257 | @ee-flow 11>3>8 | @ee-cycle 5>3>6>8>5>1>0 | @ee-intent keep storage branches internal */
final class StorageCategoryService {
    private const PREFIX = 'ee.storage.root.';
    private static ?array $roots = null;
    private static ?array $branch = null;

    public static function clearCache(): void {
        self::$roots = null;
        self::$branch = null;
    }

    public static function rootIds(): array {
        return self::$roots ??= array_map('intval', SafeMySQL::gi()->getCol(
            'SELECT option_value FROM ?n WHERE option_key LIKE ?s',
            Constants::GLOBAL_OPTIONS,
            self::PREFIX . '%'
        ));
    }

    public static function mark(int $categoryId): void {
        SysClass::setOption(self::PREFIX . $categoryId, (string) $categoryId);
        self::clearCache();
    }

    public static function forget(int $categoryId): void {
        SysClass::deleteOption(self::PREFIX . $categoryId);
        self::clearCache();
    }

    public static function contains(int $categoryId): bool {
        return isset(self::branch()[$categoryId]);
    }

    public static function publicCondition(string $column): string {
        $categoryIds = array_keys(self::branch());
        if ($categoryIds === []) {
            return '';
        }
        if (!in_array($column, ['category_id', 'p.category_id', 'c.category_id'], true)) {
            throw new \InvalidArgumentException('Unsupported category column');
        }
        return SafeMySQL::gi()->parse(' AND ' . $column . ' NOT IN (?a)', $categoryIds);
    }

    private static function branch(): array {
        if (self::$branch !== null) {
            return self::$branch;
        }
        $level = self::rootIds();
        $seen = array_fill_keys($level, true);
        while ($level !== []) {
            $children = SafeMySQL::gi()->getCol(
                'SELECT category_id FROM ?n WHERE parent_id IN (?a)',
                Constants::CATEGORIES_TABLE,
                $level
            );
            $level = array_keys(array_diff_key(array_fill_keys($children, true), $seen));
            $seen += array_fill_keys($level, true);
        }
        return self::$branch = $seen;
    }
}
