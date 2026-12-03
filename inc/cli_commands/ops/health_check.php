<?php
/**
 * CLI command: ops:health-check
 *
 * Usage:
 * php inc/cli.php ops:health-check
 */
// @ee-align 257 | @ee-flow 11>3>8
if (PHP_SAPI !== 'cli' || !defined('EE_CLI_RUN')) {
    http_response_code(404);
    exit;
}

try {
    ini_set('display_errors', 'stderr');
    $modelPath = PROJECT_ROOT_DIR . '/app/admin/models/ModelSystems.php';
    if (!is_file($modelPath) || !is_file(PROJECT_ROOT_DIR . '/inc/configuration.php')) {
        throw new RuntimeException('Health model or site configuration is missing.');
    }
    ee_cli_bootstrap_runtime();
    require_once $modelPath;
    $report = (new ModelSystems())->getHealthReport();
    echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
    return \classes\system\HealthStatus::failure($report) === null ? 0 : 1;
} catch (\Throwable $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
    exit(1);
}
