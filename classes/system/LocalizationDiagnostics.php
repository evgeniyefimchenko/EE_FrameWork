<?php

namespace classes\system;

// @ee-align 257 | @ee-flow 11>3>8
final class LocalizationDiagnostics {
    public static function check(?string $language, bool $checkUsage): array {
        $registry = LocalizationRegistry::get();
        LocalizationRegistry::assertPackageScopes();
        $names = array_keys($registry['packages']);
        $packages = array_combine($names, array_map(LocalizationRegistry::package(...), $names));
        $report = ['languages' => [], 'issues' => [], 'fallback' => Lang::fallbackCode(), 'registry' => $registry];
        $languages = $language === null ? Lang::getLangFilesWithoutExtension() : [$language];
        $allKeys = [];
        foreach (['legacy', ...array_keys($registry['namespaces'])] as $namespace) {
            $baseline = self::read($report['fallback'], $namespace, $report['issues']);
            foreach ($languages as $code) {
                $values = $code === $report['fallback'] ? $baseline : self::read($code, $namespace, $report['issues']);
                $missing = array_keys(array_diff_key($baseline, $values));
                $report['languages'][$code][$namespace] = ['keys' => count($values), 'missing' => count($missing)];
                if ($missing !== []) {
                    $report['issues'][] = ['type' => 'missing', 'language' => $code, 'namespace' => $namespace, 'keys' => $missing];
                }
                foreach (array_intersect_key($values, $baseline) as $key => $value) {
                    if (self::placeholders($value) !== self::placeholders($baseline[$key])) {
                        $report['issues'][] = ['type' => 'placeholders', 'language' => $code, 'key' => $key];
                    }
                }
                if ($checkUsage) {
                    $allKeys += array_fill_keys(array_keys($values), true);
                }
            }
        }
        foreach ($languages as $code) {
            foreach ($packages as $name => $package) {
                foreach ($package['keys'] as $key) {
                    if (Lang::find($code, $key) === null) {
                        $report['issues'][] = ['type' => 'client_key_missing', 'language' => $code, 'package' => $name, 'key' => $key];
                    }
                }
            }
            Lang::releaseCachedDictionaries();
        }
        if ($checkUsage) {
            $report['possibly_unused'] = self::possiblyUnused($allKeys, $packages);
        }
        return $report;
    }

    private static function read(string $code, string $namespace, array &$issues): array {
        $values = [];
        foreach (Lang::sourceFiles($code, $namespace) as $path) {
            $source = (string) file_get_contents($path);
            $file = substr($path, strlen(ENV_SITE_PATH));
            if (preg_match('//u', $source) !== 1) {
                $issues[] = ['type' => 'invalid_utf8_file', 'file' => $file];
                continue;
            }
            $dictionary = require $path;
            if (!is_array($dictionary)) {
                $issues[] = ['type' => 'invalid_dictionary', 'file' => $file];
                continue;
            }
            foreach ($dictionary as $key => $value) {
                if (!is_string($key) || !is_string($value) || preg_match('//u', $key . $value) !== 1
                    || ($namespace !== 'legacy' && !str_starts_with($key, $namespace . '.'))) {
                    $issues[] = ['type' => 'invalid_entry', 'file' => $file, 'key' => $key];
                    continue;
                }
                $values[$key] = $value;
            }
            $duplicates = self::duplicateKeys($source, $dictionary);
            if ($duplicates !== []) {
                $issues[] = ['type' => 'duplicate', 'file' => $file, 'keys' => $duplicates];
            }
        }
        return $values;
    }

    private static function duplicateKeys(string $source, array $dictionary): array {
        $tokens = array_values(array_filter(token_get_all($source), static fn($token): bool =>
            !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $seen = [];
        $duplicates = [];
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $key = substr($token[1], 1, -1);
            $next = $tokens[$i + 1] ?? null;
            $assignment = ($tokens[$i - 1] ?? null) === '[' && $next === ']' && ($tokens[$i + 2] ?? null) === '=';
            $arrayEntry = is_array($next) && $next[0] === T_DOUBLE_ARROW;
            if (!isset($dictionary[$key]) || (!$assignment && !$arrayEntry)) {
                continue;
            }
            if (isset($seen[$key])) {
                $duplicates[$key] = true;
            }
            $seen[$key] = true;
        }
        return array_keys($duplicates);
    }

    private static function placeholders(string $value): array {
        $value = str_replace('%%', '', $value);
        preg_match_all('/\{\{?[a-zA-Z_][\w.-]*\}\}?|%(?:\d+\$)?[-+0-9.]*[bcdeEfFgGhosuxX]/', $value, $matches);
        $named = [];
        $ordered = [];
        foreach ($matches[0] as $token) {
            if ($token[0] === '%' && !str_contains($token, '$')) {
                $ordered[] = $token;
            } else {
                $named[] = $token;
            }
        }
        sort($named);
        return [$ordered, $named];
    }

    private static function possiblyUnused(array $keys, array $packages): array {
        foreach ($packages as $package) {
            foreach ($package['keys'] as $key) {
                unset($keys[$key]);
            }
        }
        foreach (['app', 'assets/js', 'classes', 'custom/src', 'custom/modules', 'layouts'] as $directory) {
            $directory = ENV_SITE_PATH . $directory;
            if (!is_dir($directory)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!in_array($file->getExtension(), ['php', 'js'], true)
                    || str_contains($file->getPathname(), DIRECTORY_SEPARATOR . 'langs' . DIRECTORY_SEPARATOR)
                    || str_ends_with($file->getFilename(), '.min.js')) {
                    continue;
                }
                preg_match_all('/[\x22\x27`][a-z][a-z0-9_-]*\.[a-z0-9_.-]+[\x22\x27`]/i', (string) file_get_contents($file->getPathname()), $matches);
                foreach ($matches[0] as $literal) {
                    unset($keys[substr($literal, 1, -1)]);
                }
            }
        }
        return array_keys($keys);
    }
}
