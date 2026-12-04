<?php

namespace classes\system;

use classes\plugins\SafeMySQL;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-finance 9112 | @ee-intent keep money movements unique and auditable
final class PaymentSchema {
    public const PAYMENTS = ENV_DB_PREF . 'payments';
    public const REFUNDS = ENV_DB_PREF . 'payment_refunds';
    public const EVENTS = ENV_DB_PREF . 'payment_events';

    public static function installed(): bool {
        return (int) SafeMySQL::gi()->getOne(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN (?a)',
            [self::PAYMENTS, self::REFUNDS, self::EVENTS]
        ) === 3;
    }

    public static function install(): void {
        $db = SafeMySQL::gi();
        $db->query("CREATE TABLE IF NOT EXISTS ?n (
            payment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            request_hash CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
            input_hash CHAR(64) CHARACTER SET ascii NOT NULL,
            provider VARCHAR(16) NOT NULL, mode VARCHAR(8) NOT NULL, profile_hash CHAR(64) NOT NULL,
            object_type VARCHAR(64) NOT NULL, object_id VARCHAR(128) NOT NULL,
            amount_minor BIGINT UNSIGNED NOT NULL, currency CHAR(3) NOT NULL,
            refunded_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            description VARCHAR(140) NOT NULL, return_url VARCHAR(2048) NOT NULL,
            remote_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
            checkout_url TEXT DEFAULT NULL, status VARCHAR(16) NOT NULL DEFAULT 'creating',
            dispatched_at DATETIME DEFAULT NULL, verified_at DATETIME DEFAULT NULL, notified_at DATETIME DEFAULT NULL,
            reconcile_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            reconcile_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0, reconcile_failed_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY remote_payment(provider,mode,profile_hash,remote_id),
            KEY object_payments(object_type,object_id), KEY payment_filter(provider,mode,status,payment_id),
            KEY payment_reconcile(status,reconcile_at,payment_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", self::PAYMENTS);
        $db->query("CREATE TABLE IF NOT EXISTS ?n (
            refund_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            payment_id BIGINT UNSIGNED NOT NULL, request_hash CHAR(64) NOT NULL,
            reference CHAR(28) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            amount_minor BIGINT UNSIGNED NOT NULL, status VARCHAR(16) NOT NULL DEFAULT 'pending',
            remote_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
            dispatched_at DATETIME DEFAULT NULL,
            reconcile_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            reconcile_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0, reconcile_failed_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY refund_request(payment_id,request_hash), UNIQUE KEY remote_refund(payment_id,remote_id),
            KEY refund_reconcile(status,reconcile_at,refund_id),
            FOREIGN KEY (payment_id) REFERENCES ?n(payment_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", self::REFUNDS, self::PAYMENTS);
        $db->query("CREATE TABLE IF NOT EXISTS ?n (
            event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            payment_id BIGINT UNSIGNED NOT NULL, refund_id BIGINT UNSIGNED DEFAULT NULL,
            event_type VARCHAR(48) NOT NULL, status VARCHAR(16) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY payment_history(payment_id,event_id),
            FOREIGN KEY (payment_id) REFERENCES ?n(payment_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", self::EVENTS, self::PAYMENTS);
    }
}
