<?php
use classes\system\BackupService;

// @ee-align 257 | @ee-flow 11>3>8
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('PROJECT_ROOT_DIR', dirname(__DIR__));
define('EE_CLI_RUN', true);
chdir(PROJECT_ROOT_DIR);
require PROJECT_ROOT_DIR . '/inc/bootstrap.php';
ee_bootstrap_runtime();
$job = BackupService::queueBackup(['scope' => 'project_data', 'delivery_mode' => 'local_only']);
if (!$job->isSuccess()) {
    throw new RuntimeException($job->getMessage());
}
$run = BackupService::runNextQueuedJob();
$result = $run['data']['runs'][0]['data'] ?? [];
if (!$run['success'] || $run['status'] !== 'done' || $result['backup_job_id'] !== $job->getData()['backup_job_id']) {
    throw new RuntimeException($run['message'] ?? 'Snapshot job failed.');
}
echo $result['snapshot_path'] . PHP_EOL;
