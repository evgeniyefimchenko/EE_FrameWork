<?php

namespace classes\system;

use classes\plugins\SafeMySQL;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep content and its property assignments together
final class ContentWriteTransaction {
    public static function run(callable $change): OperationResult {
        $db = SafeMySQL::gi();
        $nested = (bool) $db->getOne('SELECT @@session.in_transaction');
        $savepoint = uniqid('ee_content_write_');
        if ($nested) {
            $db->query('SAVEPOINT ?n', $savepoint);
        } else {
            $db->query('START TRANSACTION');
        }
        try {
            $result = $change();
        } catch (\Throwable $error) {
            $result = OperationResult::failure($error->getMessage(), 'content_write_failed');
        } finally {
            $success = isset($result) && $result->isSuccess();
            if ($nested) {
                if (!$success) {
                    $db->query('ROLLBACK TO SAVEPOINT ?n', $savepoint);
                }
                $db->query('RELEASE SAVEPOINT ?n', $savepoint);
            } else {
                $db->query($success ? 'COMMIT' : 'ROLLBACK');
            }
        }
        return $result;
    }
}
