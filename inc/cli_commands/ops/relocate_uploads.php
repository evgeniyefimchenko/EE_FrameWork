<?php
use classes\plugins\SafeMySQL;
use classes\system\Constants;

// @ee-align 257 | @ee-flow 11>3>8
if (PHP_SAPI !== 'cli' || !defined('EE_CLI_RUN')) {
    http_response_code(404);
    exit;
}
$db = SafeMySQL::gi();
$transaction = false;
try {
    if (count($eeCliArgs) !== 1 || array_diff(array_keys($eeCliOptions), ['apply']) || ($eeCliOptions['apply'] ?? true) !== true) {
        throw new InvalidArgumentException('Usage: ops:relocate-uploads <previous-project-root> [--apply]');
    }
    $from = rtrim(str_replace('\\', '/', $eeCliArgs[0]), '/') . '/uploads/';
    if (!preg_match('~^(?:[A-Za-z]:/|/)~', $from)) {
        throw new InvalidArgumentException('Specify an absolute previous project root.');
    }
    $dir = realpath(ENV_SITE_PATH . 'uploads');
    if ($dir === false) {
        throw new RuntimeException('Restore uploads before relocating file records.');
    }
    $apply = isset($eeCliOptions['apply']);
    $db->query('START TRANSACTION');
    $transaction = true;
    $count = 0;
    $last = 0;
    do {
        $rows = $db->getAll('SELECT file_id, file_path FROM ?n WHERE file_id > ?i ORDER BY file_id LIMIT 500' .
            ($apply ? ' FOR UPDATE' : ''), Constants::FILES_TABLE, $last);
        foreach ($rows as $row) {
            $last = (int) $row['file_id'];
            $path = str_replace('\\', '/', $row['file_path']);
            if (!str_starts_with($path, $from)) {
                continue;
            }
            $new = realpath($dir . '/' . substr($path, strlen($from)));
            if ($new === false || !str_starts_with($new, $dir . DIRECTORY_SEPARATOR) || !is_file($new)) {
                throw new RuntimeException('Missing or invalid restored upload for file ID ' . $last);
            }
            if ($new !== $row['file_path']) {
                if ($apply) {
                    $db->query('UPDATE ?n SET file_path = ?s WHERE file_id = ?i', Constants::FILES_TABLE, $new, $last);
                }
                ++$count;
            }
        }
    } while (count($rows) === 500);
    $db->query('COMMIT');
    $transaction = false;
    echo json_encode(['apply' => $apply, 'changed_paths' => $count], JSON_THROW_ON_ERROR) . PHP_EOL;
    return 0;
} catch (Throwable $e) {
    if ($transaction) {
        $db->query('ROLLBACK');
    }
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    return 1;
}
