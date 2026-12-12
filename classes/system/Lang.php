<?php

namespace classes\system;

/**
 * Класс для работы с языковыми переменными
 * Загружает языковые файлы и предоставляет методы для получения переменных
 */
class Lang {
    /**
     * Массив для хранения всех языковых переменных
     * @var array
     */
    private static array $lang = [];
    private static array $langCache = [];
    private static string $currentLangCode = '';
    private static ?array $langFileMap = null;
    private static array $dictionaries = [];
    private static array $prefixIndex = [];
    private static array $missing = [];

    private static function normalizeLanguageCode(string $langCode): string {
        $normalized = strtoupper(trim(pathinfo($langCode, PATHINFO_FILENAME)));
        $normalized = preg_replace('/[^A-Z0-9_-]/', '', $normalized) ?? '';
        return $normalized;
    }

    private static function getLangDirectory(): string {
        return rtrim(ENV_SITE_PATH . ENV_PATH_LANG, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    }

    private static function getLangFileMap(): array {
        if (self::$langFileMap !== null) {
            return self::$langFileMap;
        }

        $langDir = self::getLangDirectory();
        $map = [];
        if (is_dir($langDir)) {
            foreach (glob($langDir . '*.php') ?: [] as $filePath) {
                $code = self::normalizeLanguageCode(pathinfo($filePath, PATHINFO_FILENAME));
                if ($code === '' || isset($map[$code])) {
                    continue;
                }
                $map[$code] = $filePath;
            }
        }

        self::$langFileMap = $map;
        return self::$langFileMap;
    }

    private static function resolveRequestedLanguage(string $langCode): array {
        $candidates = [
            self::normalizeLanguageCode($langCode),
            self::normalizeLanguageCode((string) (defined('ENV_DEF_LANG') ? ENV_DEF_LANG : '')),
            self::normalizeLanguageCode((string) (defined('ENV_PROTO_LANGUAGE') ? ENV_PROTO_LANGUAGE : '')),
            'EN',
        ];

        $langFileMap = self::getLangFileMap();

        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }

            if (!empty($langFileMap[$candidate]) && is_file($langFileMap[$candidate])) {
                return [
                    'code' => $candidate,
                    'path' => $langFileMap[$candidate],
                ];
            }
        }

        return [
            'code' => '',
            'path' => null,
        ];
    }

    /**
     * Загружает языковой файл и добавляет его данные в общий массив
     * @param string $filePath Путь к языковому файлу
     * @throws \RuntimeException Если файл не найден
     */
    private static function loadLangFile(string $filePath): array {
        if (!is_file($filePath)) {
            Logger::error('lang', 'Языковой файл не найден', ['file_path' => $filePath], [
                'initiator' => __FUNCTION__,
                'details' => $filePath,
            ]);
            return [];
        }

        $loaded = require $filePath;
        if (!is_array($loaded)) {
            Logger::warning('lang', 'Языковой файл вернул не массив', ['file_path' => $filePath], [
                'initiator' => __FUNCTION__,
                'details' => $filePath,
            ]);
            return [];
        }

        return $loaded;
    }

    /**
     * Инициализирует класс и загружает языковой файл
     * @param string $langCode Код языка
     */
    public static function init(string $langCode): array {
        $resolved = self::resolveRequestedLanguage($langCode);
        $resolvedLangCode = (string) ($resolved['code'] ?? '');
        $langPath = $resolved['path'] ?? null;

        if ($resolvedLangCode === '' || !is_string($langPath) || $langPath === '') {
            self::$currentLangCode = '';
            self::$lang = [];
            return self::$lang;
        }

        if (isset(self::$langCache[$resolvedLangCode]) && is_array(self::$langCache[$resolvedLangCode])) {
            self::$currentLangCode = $resolvedLangCode;
            self::$lang = self::$langCache[$resolvedLangCode];
            return self::$lang;
        }

        if ($resolvedLangCode !== self::$currentLangCode || empty(self::$lang)) {
            self::$lang = self::legacyDictionary($resolvedLangCode);
            self::$currentLangCode = $resolvedLangCode;
        }
        return self::$lang;
    }

    /**
     * Возвращает все языковые переменные
     * @return array Массив всех языковых переменных
     */
    public static function getAll(): array {
        return self::$lang;
    }

    private static function legacyDictionary(string $code): array {
        return self::$langCache[$code] ??= self::readSources(self::sourceFiles($code, 'legacy'));
    }

    public static function sourceFiles(string $code, string $namespace): array {
        $code = self::normalizeLanguageCode($code);
        $locale = strtolower($code);
        $custom = ENV_CUSTOM_PATH . 'langs/';
        if ($namespace === 'legacy') {
            return array_values(array_filter([self::getLangFilePath($code, false), $custom . $locale . '.php'], 'is_file'));
        }
        $namespaces = LocalizationRegistry::get()['namespaces'];
        if (!array_key_exists($namespace, $namespaces)) {
            return [];
        }
        $module = $namespaces[$namespace];
        $source = $module === null
            ? self::getLangDirectory() . $locale . '/' . $namespace . '.php'
            : ENV_CUSTOM_PATH . 'modules/' . $module . '/langs/' . $locale . '.php';

        return array_values(array_filter([$source, $custom . $locale . '/' . $namespace . '.php'], 'is_file'));
    }

    private static function readSources(array $paths): array {
        $values = [];
        foreach ($paths as $path) {
            $values = array_replace($values, self::loadLangFile($path));
        }
        return $values;
    }

    private static function dictionary(string $code, string $namespace): array {
        return self::$dictionaries[$code][$namespace] ??= self::readSources(self::sourceFiles($code, $namespace));
    }

    // @ee-align 257 | @ee-flow 11>3>8
    public static function load(string $namespace): array {
        $code = self::$currentLangCode ?: self::resolveLangCode('');
        return self::dictionary($code, $namespace);
    }

    public static function fallbackCode(): string {
        return self::resolveLangCode(defined('ENV_LANG_FALLBACK') ? (string) ENV_LANG_FALLBACK : 'EN');
    }

    public static function releaseCachedDictionaries(): void {
        self::$dictionaries = [];
        self::$langCache = self::$currentLangCode === '' ? [] : [self::$currentLangCode => self::$lang];
        self::$prefixIndex = [];
    }

    public static function find(string $code, string $key, bool $fallback = true): ?string {
        $namespace = explode('.', $key, 2)[0];
        $namespaces = LocalizationRegistry::get()['namespaces'];
        $modular = array_key_exists($namespace, $namespaces);
        $value = $modular ? (self::dictionary($code, $namespace)[$key] ?? null) : null;
        if ($value === null && (!$modular || $namespace === 'legacy')) {
            $value = self::legacyDictionary($code)[$key] ?? null;
        }
        if (is_string($value)) {
            return $value;
        }
        $backup = $fallback ? self::fallbackCode() : '';
        return $backup !== '' && $backup !== $code ? self::find($backup, $key, false) : null;
    }

    /**
     * Возвращает языковые переменные по указанному префиксу
     * @param string $prefix Префикс для фильтрации переменных
     * @return array Массив переменных, начинающихся с указанного префикса
     */
    public static function getByPrefix(string $prefix): array {
        if ($prefix === '') {
            return self::$lang;
        }

        $code = self::$currentLangCode ?: self::resolveLangCode('');
        $group = explode('.', $prefix, 2)[0];
        $qualified = str_contains($prefix, '.');
        $namespaces = LocalizationRegistry::get()['namespaces'];
        if ($qualified && array_key_exists($group, $namespaces)) {
            return array_filter(
                self::dictionary($code, $group),
                static fn($key): bool => str_starts_with((string) $key, $prefix),
                ARRAY_FILTER_USE_KEY
            );
        }
        if (!isset(self::$prefixIndex[$code])) {
            $index = [];
            foreach (self::legacyDictionary($code) as $key => $value) {
                $index[explode('.', (string) $key, 2)[0]][] = $key;
            }
            self::$prefixIndex[$code] = $index;
        }
        $legacy = self::legacyDictionary($code);
        $filtered = [];
        foreach (self::$prefixIndex[$code] as $namespace => $keys) {
            if ($qualified ? (string) $namespace !== $group : !str_starts_with((string) $namespace, $group)) {
                continue;
            }
            foreach ($keys as $key) {
                if (str_starts_with((string) $key, $prefix)) {
                    $filtered[$key] = $legacy[$key];
                }
            }
        }
        foreach ($namespaces as $namespace => $module) {
            if ($qualified || !str_starts_with($namespace, $group)) {
                continue;
            }
            foreach (self::dictionary($code, $namespace) as $key => $value) {
                if (str_starts_with((string) $key, $prefix)) {
                    $filtered[$key] = $value;
                }
            }
        }
        return $filtered;
    }

    /**
     * Возвращает значение конкретной языковой переменной
     * @param string $key Ключ языковой переменной
     * @param string|null $default Значение по умолчанию, если переменная не найдена
     * @return string|null Значение переменной или значение по умолчанию
     */
    public static function get(string $key, ?string $default = null): ?string {
        $code = self::$currentLangCode ?: self::resolveLangCode('');
        $value = self::find($code, $key);
        if ($value === null && defined('ENV_LANG_LOG_MISSING') && ENV_LANG_LOG_MISSING
            && count(self::$missing) < 20 && !isset(self::$missing[$code . ':' . $key])) {
            self::$missing[$code . ':' . $key] = true;
            Logger::warning('lang', 'Missing interface translation', ['language' => $code, 'key' => $key]);
        }
        return $value ?? $default;
    }

    public static function getCurrentLangCode(): string {
        return self::$currentLangCode;
    }

    public static function resolveLangCode(string $langCode): string {
        $resolved = self::resolveRequestedLanguage($langCode);
        return (string) ($resolved['code'] ?? '');
    }

    public static function getLangFilePath(string $langCode, bool $fallback = true): ?string {
        if (!$fallback) {
            $normalized = self::normalizeLanguageCode($langCode);
            if ($normalized === '') {
                return null;
            }
            $langFileMap = self::getLangFileMap();
            return isset($langFileMap[$normalized]) && is_file($langFileMap[$normalized])
                ? $langFileMap[$normalized]
                : null;
        }

        $resolved = self::resolveRequestedLanguage($langCode);
        return is_string($resolved['path'] ?? null) ? $resolved['path'] : null;
    }
    
    /**
     * Возвращает массив имён PHP-файлов в указанной папке без расширения .php
     * @return array Массив имён файлов без расширения .php
     */
    public static function getLangFilesWithoutExtension(): array {
        $phpFiles = array_keys(self::getLangFileMap());
        sort($phpFiles, SORT_STRING);
        return $phpFiles;
    }    
    
}
