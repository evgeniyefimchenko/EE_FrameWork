<?php

namespace classes\system;

// @ee-align 257 | @ee-flow 11>3>8
final class ClientLocalization {
    public static function render(string $language, array $requested, bool $authenticated = false, int $role = 0): string {
        $html = '';
        $packages = LocalizationRegistry::get()['packages'];
        foreach (array_unique(['system', ...$requested]) as $name) {
            $scope = $packages[$name]['scope'] ?? null;
            $allowed = match ($scope) {
                'public' => true,
                'account' => $authenticated,
                'manager' => $authenticated && AccessPolicy::allowsRole($role, 'manager.workspace'),
                'admin' => $authenticated && in_array($role, AccessPolicy::ADMIN_ROLES, true),
                default => false,
            };
            if (!$allowed) {
                continue;
            }
            try {
                $asset = self::asset($language, $name);
                if ($scope === 'public') {
                    $url = htmlspecialchars(self::publicUrl($asset), ENT_QUOTES, 'UTF-8');
                    $html .= '<script src="' . $url . '"></script>' . PHP_EOL;
                    continue;
                }
                $source = @file_get_contents($asset);
                if ($source === false) {
                    throw new \RuntimeException('Cannot read restricted localization cache.');
                }
                if (!headers_sent()) {
                    header('Cache-Control: private, no-store');
                }
                $html .= '<script>' . $source . '</script>' . PHP_EOL;
            } catch (\RuntimeException | \JsonException $error) {
                Logger::error('lang', 'Client localization cache unavailable', ['package' => $name, 'error' => $error->getMessage()]);
            }
        }
        return $html;
    }

    public static function publicUrl(string $asset): string {
        return rtrim((string) ENV_URL_SITE, '/') . '/uploads/runtime/lang/public/'
            . rawurlencode(basename(dirname($asset))) . '/' . rawurlencode(basename($asset));
    }

    public static function rebuild(?string $language = null, ?string $package = null): array {
        $languages = Lang::getLangFilesWithoutExtension();
        $packages = array_keys(LocalizationRegistry::get()['packages']);
        if ($language !== null && !in_array($language, $languages, true)) {
            throw new \InvalidArgumentException('Unknown interface language: ' . $language);
        }
        if ($package !== null && !in_array($package, $packages, true)) {
            throw new \InvalidArgumentException('Unknown localization package: ' . $package);
        }
        if ($package === null) {
            LocalizationRegistry::assertPackageScopes();
        }
        $result = [];
        foreach ($language === null ? $languages : [$language] as $code) {
            foreach ($package === null ? $packages : [$package] as $name) {
                $result[$code][$name] = basename(self::asset($code, $name, true));
            }
            Lang::releaseCachedDictionaries();
        }
        return $result;
    }

    public static function asset(string $language, string $name, bool $force = false): string {
        $code = Lang::resolveLangCode($language);
        $definition = LocalizationRegistry::package($name);
        if ($code === '' || $definition === null) {
            throw new \InvalidArgumentException('Unknown localization language or package.');
        }

        $state = ENV_SITE_PATH . 'uploads/tmp/lang-v1/' . $code;
        $target = $definition['scope'] === 'public'
            ? ENV_SITE_PATH . 'uploads/runtime/lang/public/' . $code
            : $state;
        $reference = $state . '/' . $name . '.ref';
        $metadata = $name === 'system' ? self::metadata($code) : [];
        $signature = self::sourceSignature($code, $definition, $metadata);
        if (!$force && ($cached = self::cachedAsset($reference, $target, $name, $signature)) !== null) {
            return $cached;
        }

        self::ensureDirectory($state);
        self::ensureDirectory($target);
        $lock = @fopen($state . '/' . $name . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open localization cache lock.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock localization cache.');
            }
            if (!$force && ($cached = self::cachedAsset($reference, $target, $name, $signature)) !== null) {
                return $cached;
            }
            $values = $metadata;
            foreach ($definition['keys'] as $key) {
                $value = Lang::find($code, $key);
                if ($value !== null) {
                    $values[$key] = $value;
                }
            }
            $source = 'Object.assign(window.LANG_VARS ??= Object.create(null), '
                . json_encode((object) $values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
                . ");\n";
            $hash = hash('sha256', $source);
            $asset = $target . '/' . $name . '.' . $hash . '.js';
            if (!is_file($asset) || filesize($asset) === 0 || ($force && hash_file('sha256', $asset) !== $hash)) {
                self::atomicWrite($asset, $source);
            }
            self::atomicWrite($reference, $signature . ' ' . $hash);
            return $asset;
        } finally {
            fclose($lock);
        }
    }

    private static function sourceSignature(string $code, array $definition, array $metadata): string {
        $namespaces = LocalizationRegistry::get()['namespaces'];
        $sources = [];
        foreach ($definition['keys'] as $key) {
            $namespace = explode('.', $key, 2)[0];
            $sources[array_key_exists($namespace, $namespaces) ? $namespace : 'legacy'] = true;
        }
        $parts = [ENV_VERSION_CORE, $definition, $metadata, Lang::fallbackCode()];
        foreach (array_unique([$code, Lang::fallbackCode()]) as $locale) {
            foreach (array_keys($sources) as $namespace) {
                foreach (Lang::sourceFiles($locale, $namespace) as $path) {
                    $parts[] = [$path, filemtime($path), filesize($path)];
                }
            }
        }
        return hash('sha256', serialize($parts));
    }

    private static function cachedAsset(string $reference, string $target, string $name, string $signature): ?string {
        // A missing reference is normal after a fresh deployment or a cache purge.
        $entry = @file_get_contents($reference, false, null, 0, 130);
        if ($entry === false || !preg_match('/\A' . $signature . ' ([a-f0-9]{64})\z/', $entry, $matches)) {
            return null;
        }
        $asset = $target . '/' . $name . '.' . $matches[1] . '.js';
        return is_file($asset) && filesize($asset) > 0 ? $asset : null;
    }

    private static function ensureDirectory(string $path): void {
        if (!is_dir($path) && !@mkdir($path, 0775, true) && !is_dir($path)) {
            throw new \RuntimeException('Cannot create localization cache directory.');
        }
    }

    private static function atomicWrite(string $path, string $contents): void {
        $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            if (file_put_contents($temporary, $contents) !== strlen($contents)
                || !chmod($temporary, 0664) || !rename($temporary, $path)) {
                throw new \RuntimeException('Cannot publish localization cache file.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private static function metadata(string $code): array {
        return [
            'ENV_SITE_NAME' => ENV_SITE_NAME,
            'ENV_DOMEN_NAME' => ENV_DOMEN_NAME,
            'ENV_URL_SITE' => ENV_URL_SITE,
            'ENV_DEF_LANG' => Lang::resolveLangCode((string) ENV_PROTO_LANGUAGE),
            'ENV_PROTO_LANGUAGE' => ENV_PROTO_LANGUAGE,
            'ENV_CURRENT_LANG' => $code,
            'ENV_CURRENT_LANG_LOCALE' => ee_get_lang_locale($code),
            'ENV_AVAILABLE_LANGS' => ee_get_interface_lang_codes(),
            'ENV_AVAILABLE_INTERFACE_LANGS' => ee_get_interface_lang_codes(),
            'ENV_AVAILABLE_CONTENT_LANGS' => ee_get_content_lang_codes(),
            'ENV_VERSION_CORE' => ENV_VERSION_CORE,
            'ENV_COMPRESS_HTML' => ENV_COMPRESS_HTML,
        ];
    }
}
