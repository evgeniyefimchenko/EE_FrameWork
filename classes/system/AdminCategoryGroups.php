<?php

namespace classes\system;

use classes\plugins\SafeMySQL;

/** @ee-align 257 | @ee-flow 11>3>8 | @ee-intent organize the admin list independently of content structure */
final class AdminCategoryGroups {
    private const GROUP = 'ee.admin.category.group.';
    private const MEMBER = 'ee.admin.category.member.';

    public static function names(): array {
        return SafeMySQL::gi()->getIndCol('option_id',
            'SELECT option_id, option_value FROM ?n WHERE option_key LIKE ?s ORDER BY option_value, option_id',
            Constants::GLOBAL_OPTIONS, self::GROUP . '%');
    }

    public static function assignments(array $categoryIds): array {
        if (!$categoryIds) {
            return [];
        }
        return SafeMySQL::gi()->getIndCol('category_id',
            'SELECT c.category_id, o.option_value FROM ?n c JOIN ?n o ON o.option_key = CONCAT(?s, c.category_id)
             WHERE c.category_id IN (?a)', Constants::CATEGORIES_TABLE, Constants::GLOBAL_OPTIONS, self::MEMBER, $categoryIds);
    }

    /** Used by ModelCategories::getCategoriesData on both the count and the paginated results. */
    public static function listCondition(?int $groupId, string $categoryAlias = ''): string {
        if ($groupId === null) {
            return '';
        }
        $db = SafeMySQL::gi();
        $categoryId = $categoryAlias === '' ? 'category_id' : $db->parse('?n.category_id', $categoryAlias);
        $lookup = $db->parse('SELECT 1 FROM ?n m WHERE m.option_key = CONCAT(?s, ?p)', Constants::GLOBAL_OPTIONS, self::MEMBER, $categoryId);
        return $groupId === 0 ? 'NOT EXISTS (' . $lookup . ')' :
            'EXISTS (' . $lookup . $db->parse(' AND m.option_value = ?s)', (string) $groupId);
    }

    public static function saveName(string $name, ?int $groupId = null): OperationResult {
        $name = trim($name);
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 80 || preg_match('/[[:cntrl:]]/u', $name)) {
            return OperationResult::validation('Введите название группы длиной от 1 до 80 символов.');
        }
        $key = self::GROUP . hash('sha256', mb_strtolower($name, 'UTF-8'));
        return ContentWriteTransaction::run(static function () use ($key, $name, $groupId) {
            $db = SafeMySQL::gi();
            if ($groupId === null) {
                $db->query('INSERT INTO ?n (option_key, option_value) VALUES (?s, ?s)
                    ON DUPLICATE KEY UPDATE option_id = LAST_INSERT_ID(option_id)', Constants::GLOBAL_OPTIONS, $key, $name);
                return OperationResult::success((int) $db->insertId());
            }
            if (!self::lockGroup($groupId)) {
                return OperationResult::validation('Группа не найдена.');
            }
            $db->query('UPDATE IGNORE ?n SET option_key = ?s, option_value = ?s WHERE option_id = ?i',
                Constants::GLOBAL_OPTIONS, $key, $name, $groupId);
            $stored = $db->getOne('SELECT option_key FROM ?n WHERE option_id = ?i FOR UPDATE', Constants::GLOBAL_OPTIONS, $groupId);
            return $stored === $key ? OperationResult::success($groupId) : OperationResult::validation('Группа с этим названием уже существует.');
        });
    }

    public static function assign(int $categoryId, int $groupId): OperationResult {
        return ContentWriteTransaction::run(static function () use ($categoryId, $groupId) {
            $db = SafeMySQL::gi();
            if (!$db->getOne('SELECT category_id FROM ?n WHERE category_id = ?i FOR UPDATE', Constants::CATEGORIES_TABLE, $categoryId)) {
                return OperationResult::validation('Категория не найдена.');
            }
            if ($groupId === 0) {
                self::forgetCategory($categoryId);
            } else {
                if (!self::lockGroup($groupId)) {
                    return OperationResult::validation('Группа не найдена.');
                }
                $db->query('INSERT INTO ?n (option_key, option_value) VALUES (?s, ?s)
                    ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)',
                    Constants::GLOBAL_OPTIONS, self::MEMBER . $categoryId, (string) $groupId);
            }
            return OperationResult::success($categoryId);
        });
    }

    public static function remove(int $groupId): OperationResult {
        return ContentWriteTransaction::run(static function () use ($groupId) {
            if (!self::lockGroup($groupId)) {
                return OperationResult::validation('Группа не найдена.');
            }
            $db = SafeMySQL::gi();
            $db->query('DELETE FROM ?n WHERE option_key LIKE ?s AND option_value = ?s', Constants::GLOBAL_OPTIONS, self::MEMBER . '%', (string) $groupId);
            $db->query('DELETE FROM ?n WHERE option_id = ?i', Constants::GLOBAL_OPTIONS, $groupId);
            return OperationResult::success($groupId);
        });
    }

    public static function forgetCategory(int $categoryId): void {
        SysClass::deleteOption(self::MEMBER . $categoryId);
    }

    private static function lockGroup(int $groupId): bool {
        return (bool) SafeMySQL::gi()->getOne('SELECT option_id FROM ?n WHERE option_id = ?i AND option_key LIKE ?s FOR UPDATE',
            Constants::GLOBAL_OPTIONS, $groupId, self::GROUP . '%');
    }
}
