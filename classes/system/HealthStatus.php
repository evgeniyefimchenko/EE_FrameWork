<?php
namespace classes\system;

// @ee-align 257 | @ee-flow 11>3>8
final class HealthStatus {
    public static function failure(array $report): ?string {
        foreach (['database_connected', 'core_tables_ok', 'auth_tables_ok', 'cron_tables_ok'] as $name) {
            if (($report['install'][$name] ?? false) !== true) {
                return $name;
            }
        }
        $critical = $report['alerts_summary']['critical'] ?? null;
        return $critical === 0 ? null : 'alerts_summary.critical';
    }
}
