<?php

// @ee-align 257 | @ee-flow 11>3>8
if (PHP_SAPI !== 'cli' || !defined('EE_CLI_RUN')) {
    http_response_code(404);
    exit;
}

$result = \classes\system\ProjectModuleRegistry::forProject()->inspect();
$result['core_capabilities'] = \classes\system\AccessPolicy::CORE;
echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
return $result['errors'] === [] ? 0 : 1;
