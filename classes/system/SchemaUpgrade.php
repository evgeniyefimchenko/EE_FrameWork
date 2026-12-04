<?php
namespace classes\system;
use classes\plugins\SafeMySQL;

// @ee-align 257 | @ee-flow 11>3>8
final class SchemaUpgrade {
    private const OPTION = 'ee.schema_revision';
    private const REVISION = '2';

    public static function run(bool $apply): array {
        $db = SafeMySQL::gi();
        $lock = 'ee.upgrade.' . substr(hash('sha256', ENV_DB_NAME . '/' . Constants::GLOBAL_OPTIONS), 0, 40);
        if ($apply && (int) $db->getOne('SELECT GET_LOCK(?s, 5)', $lock) !== 1) {
            throw new \RuntimeException('Another schema upgrade is in progress.');
        }
        try {
            $stored = SysClass::getOption(self::OPTION);
            $revision = $stored === null || $stored === false ? '0' : (string) $stored;
            if (!in_array($revision, ['0', '1', self::REVISION], true)) {
                throw new \RuntimeException('Unsupported schema revision: ' . $revision);
            }
            $hasColumn = ApiKeyService::hasScopeColumn();
            $hasPayments = PaymentSchema::installed();
            $pending = [];
            if ($revision === '0' || !$hasColumn) {
                $pending[] = 'api_key_scopes';
            }
            if ($revision !== self::REVISION || !$hasPayments) {
                $pending[] = 'payments';
            }
            if ($apply && $pending) {
                if (!$hasColumn) {
                    ApiKeyService::upgradeScopes();
                }
                if (!ApiKeyService::hasScopeColumn()) {
                    throw new \RuntimeException('API key scope migration did not complete.');
                }
                if (!$hasPayments) {
                    PaymentSchema::install();
                }
                if (!PaymentSchema::installed()) {
                    throw new \RuntimeException('Payment ledger migration did not complete.');
                }
                SysClass::setOption(self::OPTION, self::REVISION);
            }
            return [
                'revision' => $apply && $pending ? self::REVISION : $revision,
                'pending' => $apply ? [] : $pending,
                'applied' => $apply ? $pending : [],
            ];
        } finally {
            if ($apply) {
                $db->getOne('SELECT RELEASE_LOCK(?s)', $lock);
            }
        }
    }
}
