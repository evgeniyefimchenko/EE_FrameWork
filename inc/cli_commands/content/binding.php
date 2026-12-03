<?php

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent read or bind a project key without changing the property value
use classes\system\ContentBindingService;

if (PHP_SAPI !== 'cli' || !defined('EE_CLI_RUN')) {
    http_response_code(404);
    exit;
}

try {
    $write = $eeCliCommand === 'content:bind';
    $allowed = $write ? ['category', 'set', 'property', 'field', 'lang', 'replace'] : ['lang'];
    if (count($eeCliArgs) !== 1 || array_diff(array_keys($eeCliOptions), $allowed)) {
        throw new InvalidArgumentException('Supply one content key and the documented command options.');
    }
    $key = $eeCliArgs[0];
    $language = $eeCliOptions['lang'] ?? null;
    if (isset($eeCliOptions['lang']) && !is_string($language)) {
        throw new InvalidArgumentException('--lang requires a content language.');
    }
    if ($write) {
        foreach (['category', 'set', 'property'] as $name) {
            $id = $eeCliOptions[$name] ?? null;
            if (!is_string($id) || !ctype_digit($id) || (int) $id < 1 || (int) $id > 4294967295) {
                throw new InvalidArgumentException("--$name requires a positive integer ID.");
            }
        }
        if (!is_string($eeCliOptions['field'] ?? null)) {
            throw new InvalidArgumentException('--field requires the field UID.');
        }
        if (isset($eeCliOptions['replace']) && $eeCliOptions['replace'] !== true) {
            throw new InvalidArgumentException('--replace is a flag without a value.');
        }
        $data = ContentBindingService::bind(
            $key, (int) $eeCliOptions['category'], (int) $eeCliOptions['set'], (int) $eeCliOptions['property'],
            $eeCliOptions['field'], $language, isset($eeCliOptions['replace'])
        );
    } else {
        $data = ['key' => $key, 'value' => ContentBindingService::read($key, $language)];
    }
    echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    return 0;
} catch (InvalidArgumentException | DomainException $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    return 2;
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'error' => 'Unable to resolve or store the content binding.']) . PHP_EOL;
    return 1;
}
