<?php
// @ee-align 257 | @ee-flow 11>3>8
if (PHP_SAPI !== 'cli' || !defined('EE_CLI_RUN')) {
    http_response_code(404);
    exit;
}
try {
    if (count($eeCliArgs) !== 1 || $eeCliOptions) {
        throw new InvalidArgumentException('Usage: ops:verify-snapshot <directory>');
    }
    $dir = realpath($eeCliArgs[0]);
    if ($dir === false || !is_file($dir . '/manifest.json')) {
        throw new RuntimeException('Missing snapshot manifest.');
    }
    $manifest = json_decode(file_get_contents($dir . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    $verified = [];
    foreach (['db_archive' => 'db_tables', 'files_archive' => 'file_items'] as $key => $planKey) {
        $name = $manifest[$key] ?? null;
        if ($name === '' && empty($manifest['plan'][$planKey]) && empty($manifest['checksum'][$key])) {
            continue;
        }
        if (!is_string($name) || !preg_match('/\A[\w.-]+\.zip\z/D', $name)) {
            throw new RuntimeException('Invalid archive name: ' . $key);
        }
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        $digest = $manifest['checksum'][$key] ?? '';
        if (!is_string($digest) || !is_file($path) || is_link($path) || !hash_equals($digest, (string) hash_file('sha256', $path))) {
            throw new RuntimeException('Snapshot checksum mismatch: ' . $key);
        }
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true || $zip->numFiles < 1) {
            throw new RuntimeException('Invalid ZIP: ' . $name);
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $member = $zip->getNameIndex($i);
            if (!$member || preg_match('~(^/|\\\\|:|[\x00-\x1f]|(?:^|/)\.\.?(?:/|$))~', $member)) {
                throw new RuntimeException('Invalid ZIP member name.');
            }
            if ($zip->getExternalAttributesIndex($i, $os, $attr) && $os === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                throw new RuntimeException('Linked ZIP member.');
            }
            if ($key === 'db_archive' && ($zip->numFiles !== 1 || !preg_match('/\A[\w.-]+\.sql\z/D', $member))) {
                throw new RuntimeException('Expected one SQL dump.');
            }
        }
        $zip->close();
        $verified[$key] = $name;
    }
    if (!$verified) {
        throw new RuntimeException('Snapshot is empty.');
    }
    echo json_encode($verified, JSON_THROW_ON_ERROR) . PHP_EOL;
    return 0;
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    return 1;
}
