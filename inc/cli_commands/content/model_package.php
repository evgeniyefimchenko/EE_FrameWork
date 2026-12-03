<?php

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent preview and apply versioned content declarations
use classes\system\ContentModelPackage;

if (PHP_SAPI !== 'cli' || !defined('EE_CLI_RUN')) {
    http_response_code(404);
    exit;
}

$mode = substr($eeCliCommand, strlen('content:model-'));
try {
    if ($mode === 'export') {
        $lang = $eeCliOptions['lang'] ?? ee_get_default_content_lang_code();
        if ($eeCliArgs || array_diff(array_keys($eeCliOptions), ['lang']) || !is_string($lang)) {
            throw new InvalidArgumentException('Usage: content:model-export [--lang=RU]');
        }
        $lang = strtoupper(trim($lang));
        $package = [];
    } else {
        if ($eeCliOptions || count($eeCliArgs) !== 1 || !is_file($eeCliArgs[0]) || !is_readable($eeCliArgs[0])) {
            throw new InvalidArgumentException("Usage: content:model-$mode <readable package.json>");
        }
        $package = json_decode(file_get_contents($eeCliArgs[0]), true, flags: JSON_THROW_ON_ERROR);
        $lang = $package['language_code'] ?? null;
        if (!is_string($lang)) {
            throw new InvalidArgumentException('Missing package language_code.');
        }
    }
    $result = (new ContentModelPackage($lang))->run($mode, $package);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
    return 0;
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    return 1;
}
