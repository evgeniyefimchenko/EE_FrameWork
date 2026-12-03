<?php

// @ee-align 257 | @ee-flow 11>3>8
const EE_MIN_PHP_VERSION = '8.5.0';

if (version_compare(PHP_VERSION, EE_MIN_PHP_VERSION, '<')) {
    $message = 'EE_FrameWork требует PHP ' . EE_MIN_PHP_VERSION . ' или выше. Текущая версия: ' . PHP_VERSION . PHP_EOL;
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        file_put_contents('php://stderr', $message);
    } else {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo $message;
    }
    exit(1);
}

/**
 * Класс AutoloadManager управляет core автозагрузкой классов и трейтов.
 * Пользовательский слой `custom/` подключается отдельно через bootstrap.
 */
class AutoloadManager {

    private static $initialized = false;

    /**
     * @var array Карта классов для автозагрузки.
     */
    private static $classesMap = [];

    /**
     * @var array Массив путей к автозагрузчикам Composer.
     */
    private static $composerAutoloaders = [];

    /**
     * Устанавливает значения по умолчанию для пространств имен.
     */
    private static function setDefaultNamespaces() {
        self::addNamespace('classes\system', ENV_SITE_PATH . 'classes' . ENV_DIRSEP . 'system' . ENV_DIRSEP);
        self::addClassMap('classes\plugins\HTTPRequester', ENV_SITE_PATH . 'classes' . ENV_DIRSEP . 'plugins' . ENV_DIRSEP . 'HTTPRequester.php');
        $safeMysqlPath = ENV_SITE_PATH . 'classes' . ENV_DIRSEP . 'plugins' . ENV_DIRSEP . 'SafeMySQL.php';
        if (!file_exists($safeMysqlPath)) {
            $safeMysqlPath = ENV_SITE_PATH . 'classes' . ENV_DIRSEP . 'plugins' . ENV_DIRSEP . 'safemysql.php';
        }
        self::addClassMap('classes\plugins\SafeMySQL', $safeMysqlPath);
        self::addNamespace('classes\helpers', ENV_SITE_PATH . 'classes' . ENV_DIRSEP . 'helpers' . ENV_DIRSEP);
        // Для возможности использования trait в классе ControllerAdmin
        self::addNamespace('app\admin', ENV_SITE_PATH . ENV_APP_DIRECTORY . ENV_DIRSEP . 'admin' . ENV_DIRSEP, true,
                [ENV_SITE_PATH . ENV_APP_DIRECTORY . ENV_DIRSEP . 'admin' . ENV_DIRSEP . 'views']);
    }

    /**
     * Инициализирует автозагрузчик
     */
    public static function init() {
        if (self::$initialized) {
            return; // Если автозагрузчик уже инициализирован, выходим
        }
        // Core плагины и системные зависимости подключаются тут
        AutoloadManager::addPluginFromComposerJson(ENV_SITE_PATH . 'classes' . ENV_DIRSEP . 'plugins' . ENV_DIRSEP . 'PHPMailer');
        // Далее подключаются системные классы
        self::setDefaultNamespaces();
        spl_autoload_register([self::class, 'loadClass']);
        self::$initialized = true;
    }

    /**
     * Возвращает статус инициализации core autoloader.
     */
    public static function isInitialized(): bool {
        return self::$initialized;
    }

    /**
     * Добавляет все PHP-классы из указанной директории в карту классов, используя заданное пространство имен
     * Позволяет исключать указанные директории из рекурсивного поиска
     * @param string $namespace Пространство имен для всех классов в директории
     * @param string $path Путь к директории с классами (абсолютный путь)
     * @param bool $recursive Определяет, следует ли включать вложенные директории в поиск (по умолчанию true)
     * @param array $excludeDirs Директории, которые следует исключить из поиска. Пути должны быть абсолютными
     * @throws Exception Если директория не найдена
     */
    public static function addNamespace(string $namespace, string $path, bool $recursive = true, array $excludeDirs = []): void {
        if (!is_dir($path)) {
            die("Directory not found: $path");
        }
        $directoryIterator = new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS);
        $filterIterator = new RecursiveCallbackFilterIterator($directoryIterator, function ($current, $key, $iterator) use ($excludeDirs) {
                    if ($current->isDir()) {
                        $path = $current->getRealPath();
                        foreach ($excludeDirs as $excludeDir) {
                            if (strpos($path, $excludeDir) === 0) {
                                return false;
                            }
                        }
                    }
                    return true;
                });
        if ($recursive) {
            $iterator = new RecursiveIteratorIterator($filterIterator, RecursiveIteratorIterator::LEAVES_ONLY);
        } else {
            $iterator = $filterIterator;
        }
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $relativePath = str_replace([$path, '.php', DIRECTORY_SEPARATOR], ['', '', '\\'], $file->getRealPath());
                $className = $namespace . '\\' . ltrim($relativePath, '\\');
                self::addClassMap($className, $file->getRealPath());
            }
        }
    }

    /**
     * Добавляет класс и его путь в карту автозагрузки
     * Позволяет перезаписывать существующие ключи, если путь отличается (с предупреждением)
     * @param string $className Полное имя класса (ключ)
     * @param string $path      Абсолютный путь к файлу (значение)
     * @return void
     */
    public static function addClassMap(string $className, string $path): void {
        $normalizedClassName = self::normalizeClassName($className);
        if ($normalizedClassName === '') {
            return;
        }
        if (isset(self::$classesMap[$normalizedClassName])) {
            if (self::$classesMap[$normalizedClassName] !== $path) {
                self::$classesMap[$normalizedClassName] = $path;
            }
            return;
        }
        self::$classesMap[$normalizedClassName] = $path;
    }

    /**
     * Добавляет автозагрузчик Composer для плагина
     * @param string $autoloaderPath Путь к файлу автозагрузчика Composer
     */
    public static function addComposerAutoloader($autoloaderPath) {
        $normalizedPath = self::normalizePath((string) $autoloaderPath);
        if ($normalizedPath === '') {
            return;
        }
        if (!in_array($normalizedPath, self::$composerAutoloaders, true)) {
            self::$composerAutoloaders[] = $normalizedPath;
        }
    }

    /**
     * Читает файл composer.json плагина и добавляет пространства имен и пути в карту классов
     * @param string $pluginPath Путь к папке плагина
     */
    public static function addPluginFromComposerJson($pluginPath) {
        $composerJsonPath = $pluginPath . '/composer.json';
        if (!file_exists($composerJsonPath)) {
            throw new Exception("composer.json not found in $pluginPath");
        }
        $composerConfig = json_decode(file_get_contents($composerJsonPath), true);
        if (isset($composerConfig['autoload']['psr-4'])) {
            foreach ($composerConfig['autoload']['psr-4'] as $namespace => $path) {
                $fullPath = rtrim($pluginPath . DIRECTORY_SEPARATOR . trim($path, '/\\'), DIRECTORY_SEPARATOR);
                $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fullPath), RecursiveIteratorIterator::LEAVES_ONLY);
                foreach ($files as $file) {
                    if ($file->isFile() && $file->getExtension() == 'php') {
                        $relativePath = str_replace([$fullPath, '.php'], '', $file->getRealPath());
                        $relativePath = str_replace(DIRECTORY_SEPARATOR, '\\', $relativePath);
                        $className = trim($namespace, '\\') . '\\' . ltrim($relativePath, '\\');
                        self::addClassMap($className, $file->getRealPath());
                    }
                }
            }
        }
    }

    /**
     * Загружает класс или трейт, используя заданную карту классов или автозагрузчики Composer
     * @param string $className Имя класса или трейта для загрузки
     */
    private static function loadClass($className) {
        $normalizedClassName = self::normalizeClassName((string) $className);
        if ($normalizedClassName !== '' && isset(self::$classesMap[$normalizedClassName])) {
            require_once self::$classesMap[$normalizedClassName];
            return;
        }
        foreach (self::$composerAutoloaders as $autoloaderPath) {
            if (file_exists($autoloaderPath)) {
                require_once $autoloaderPath;
                if (class_exists($className, false) || trait_exists($className, false)) {
                    return;
                }
            }
        }
        if (!headers_sent()) {
            header("HTTP/1.0 404 Not Found");
        }
        // Добавляем отладочную информацию
        $backtrace = debug_backtrace();
        echo "Класс или трейт не найден: $className<br>";
        echo "Стек вызовов:<br>";
        foreach ($backtrace as $trace) {
            echo "Файл: " . (isset($trace['file']) ? $trace['file'] : 'Неизвестный') . "<br>";
            echo "Строка: " . (isset($trace['line']) ? $trace['line'] : 'Неизвестная') . "<br>";
            echo "Функция: " . (isset($trace['function']) ? $trace['function'] : 'Неизвестная') . "<br>";
            echo "Класс: " . (isset($trace['class']) ? $trace['class'] : 'Неизвестный') . "<br><br>";
        }
        exit;
    }

    /**
     * Вернёт всю карту загрузки
     */
    public static function showClassMap() {
        return self::$classesMap;
    }

    private static function normalizePath(string $path): string {
        $path = trim($path);
        if ($path === '') {
            return '';
        }

        $realPath = realpath($path);
        if ($realPath !== false) {
            return $realPath;
        }

        return str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    }

    private static function normalizeClassName(string $className): string {
        $className = trim($className, "\\ \t\n\r\0\x0B");
        if ($className === '') {
            return '';
        }

        return strtolower($className);
    }
}
