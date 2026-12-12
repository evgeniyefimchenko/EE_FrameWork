<?php

use classes\system\ClientLocalization;
use classes\system\Lang;
use classes\system\LocalizationDiagnostics;

// @ee-align 257 | @ee-flow 11>3>8
try {
    $language = strtoupper(trim((string) ($eeCliOptions['lang'] ?? '')));
    $language = $language === '' ? null : $language;
    if ($eeCliCommand === 'lang:rebuild') {
        $package = isset($eeCliOptions['package']) ? (string) $eeCliOptions['package'] : null;
        $response = ['assets' => ClientLocalization::rebuild($language, $package)];
        $exit = 0;
    } else {
        if ($language !== null && !in_array($language, Lang::getLangFilesWithoutExtension(), true)) {
            throw new InvalidArgumentException('Unknown interface language: ' . $language);
        }
        $response = LocalizationDiagnostics::check($language, isset($eeCliOptions['usage']));
        $exit = isset($eeCliOptions['strict']) && $response['issues'] !== [] ? 1 : 0;
    }
    echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), PHP_EOL;
    return $exit;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    return 1;
}
