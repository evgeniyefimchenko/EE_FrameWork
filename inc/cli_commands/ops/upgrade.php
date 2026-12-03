<?php
// @ee-align 257 | @ee-flow 11>3>8
if (PHP_SAPI !== 'cli' || !defined('EE_CLI_RUN')) {
    http_response_code(404);
    exit;
}
try {
    if ($eeCliArgs || array_diff(array_keys($eeCliOptions), ['apply']) || ($eeCliOptions['apply'] ?? true) !== true) {
        throw new InvalidArgumentException('Usage: ops:upgrade [--apply]');
    }
    echo json_encode(\classes\system\SchemaUpgrade::run(isset($eeCliOptions['apply'])), JSON_THROW_ON_ERROR) . PHP_EOL;
    return 0;
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    return 1;
}
