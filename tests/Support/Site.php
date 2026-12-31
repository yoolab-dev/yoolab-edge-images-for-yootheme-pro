<?php

declare(strict_types=1);

// One request on a site with YOOtheme, for the classes that ask YOOtheme for something. The PHP functions that only work
// once per process (shutdown functions, response headers) stand here in the plugin's namespaces and keep what they get.

namespace YooEdge {
    function register_shutdown_function(callable $callback): void
    {
        $GLOBALS['edge_shutdown'][] = $callback;
    }

    function headers_sent(): bool
    {
        return $GLOBALS['edge_headers_sent'] ?? false;
    }

    /** A folder per site: tests of several mutants run at the same time, and the log keeps its markers here. */
    function sys_get_temp_dir(): string
    {
        return $GLOBALS['edge_temp'] ?? \sys_get_temp_dir();
    }

    function header_remove(string $name): void
    {
        $GLOBALS['edge_headers_removed'][] = $name;
    }
}

namespace YooEdge\R2 {
    function register_shutdown_function(callable $callback): void
    {
        $GLOBALS['edge_shutdown'][] = $callback;
    }
}

namespace YooEdge\Tests\Support {
    use YooEdge\Http;
    use YooEdge\R2\Settings;
    use YooEdge\R2\Uploader;
    use YooEdge\ResolveListener;
    use YooEdge\SourceGuard;
    use YooEdge\UsageMeter;
    use YOOtheme\Config;
    use YOOtheme\Path;
    use YOOtheme\Storage;

    final class Site
    {
        public readonly string $root;
        public readonly Config $config;
        public readonly Storage $storage;
        private readonly string $previousLog;

        /** @param array<string, mixed> $config on top of a supported YOOtheme Pro with readable addresses */
        public function __construct(array $config = [])
        {
            $this->root = sys_get_temp_dir() . '/edge-site-' . bin2hex(random_bytes(6));
            mkdir($this->root . '/theme/cache', 0755, true);
            $this->config = new Config($config + [
                'theme.version' => '5.0.60',
                'app.sef' => true,
                'image.cacheDir' => '~theme/cache',
            ]);
            $this->storage = new Storage();
            $GLOBALS['yootheme_test'] = [Config::class => $this->config, Storage::class => $this->storage];
            Path::$root = $this->root;
            $this->previousLog = (string) ini_get('error_log');
            ini_set('error_log', $this->root . '/php.log');
            $GLOBALS['edge_temp'] = $this->root;
            $this->newRequest();
        }

        /** What PHP forgets between two requests. */
        public function newRequest(): void
        {
            foreach ([[ResolveListener::class, 'index', null], [ResolveListener::class, 'failed', false], [Uploader::class, 'queue', []],
                [Uploader::class, 'hooked', false], [UsageMeter::class, 'pending', []], [UsageMeter::class, 'hooked', false]] as [$class, $name, $value]) {
                new \ReflectionProperty($class, $name)->setValue(null, $value);
            }
            SourceGuard::reset();
            $GLOBALS['edge_shutdown'] = $GLOBALS['edge_headers_removed'] = [];
            $GLOBALS['edge_headers_sent'] = false;
        }

        /** The end of the request: what was put off until after the answer runs now. */
        public function finish(): void
        {
            foreach ($GLOBALS['edge_shutdown'] as $callback) {
                $callback();
            }
        }

        public function file(string $path, string $bytes): string
        {
            $file = "{$this->root}/{$path}";
            is_dir(dirname($file)) || mkdir(dirname($file), 0755, true);
            file_put_contents($file, $bytes);

            return $file;
        }

        /** @return list<array<string, mixed>> the log lines of this site */
        public function log(): array
        {
            $lines = is_file($this->root . '/php.log') ? (array) file($this->root . '/php.log', FILE_IGNORE_NEW_LINES) : [];

            return array_map(static fn(string $line): array => json_decode((string) strstr($line, '{'), true), $lines);
        }

        public function close(): void
        {
            ini_set('error_log', $this->previousLog);
            $this->newRequest();
            unset($GLOBALS['yootheme_test'], $GLOBALS['edge_temp']);
            Http::useTransport(null);
            Settings::use(null);
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->root);
        }
    }
}
