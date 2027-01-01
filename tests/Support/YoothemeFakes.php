<?php

declare(strict_types=1);

// The part of YOOtheme Pro that the plugin talks to, written by hand after its public API. app() gives out what a test puts
// into $GLOBALS['yootheme_test'], by class name; without it every call fails, as on a site where YOOtheme is broken.

namespace YOOtheme {
    class Config
    {
        /** @param array<string, mixed> $values */
        public function __construct(public array $values = []) {}

        public function get(string $key, mixed $default = null): mixed
        {
            return $this->values[$key] ?? $default;
        }

        public function set(string $key, mixed $value): static
        {
            $this->values[$key] = $value;

            return $this;
        }
    }

    /** What YOOtheme keeps between requests. */
    class Storage extends Config {}

    class Translator
    {
        public function trans(string $text): string
        {
            return "[{$text}]";
        }
    }

    class Application
    {
        /** @var list<string> the module files it was given */
        public static array $loaded = [];

        public static function getInstance(): static
        {
            return new static();
        }

        public function load(string $path): void
        {
            self::$loaded[] = $path;
        }
    }

    /** "~" is the site's folder, here the value of `root`. */
    class Path
    {
        public static string $root = '/site';

        public static function resolve(string ...$paths): string
        {
            $path = implode('/', $paths);

            return str_starts_with($path, '~') ? rtrim(self::$root . '/' . ltrim(substr($path, 1), '/'), '/') : $path;
        }

        public static function relative(string $from, string $to): string
        {
            return str_replace('~assets', 'theme', $to);
        }
    }

    class Url
    {
        public static function to(string $path): string
        {
            return '/' . $path;
        }
    }

    class Event
    {
        /** @var list<string> */
        public static array $emitted = [];

        public static function emit(string $event, mixed ...$arguments): mixed
        {
            self::$emitted[] = $event;

            return $arguments[0] ?? null;
        }
    }

    function app(string $id): object
    {
        return $GLOBALS['yootheme_test'][$id] ?? throw new \LogicException("{$id} is not registered");
    }
}

namespace YOOtheme\Image\Listener {
    class LoadImageUrl
    {
        /** `xx/<name>-<key>.<type>`, as YOOtheme names a resized picture. @param array<string, string> $params */
        public static function getCacheKey(string $file, array $params): string
        {
            $type = explode(',', $params['type'] ?? '')[0] ?: pathinfo($file, PATHINFO_EXTENSION);

            return substr($params['cachekey'], 0, 2) . '/' . pathinfo($file, PATHINFO_FILENAME) . "-{$params['cachekey']}.{$type}";
        }
    }
}

namespace YOOtheme\Http {
    class Uri
    {
        public function __construct(private readonly string $path) {}

        public function getPath(): string
        {
            return $this->path;
        }
    }

    class Request
    {
        /** @param array<string, mixed> $query */
        public function __construct(private readonly string $path, private readonly array $query = [], private readonly string $method = 'GET') {}

        public function getUri(): Uri
        {
            return new Uri($this->path);
        }

        public function getMethod(): string
        {
            return $this->method;
        }

        /** @return array<string, mixed> */
        public function getQueryParams(): array
        {
            return $this->query;
        }
    }

    class Response
    {
        /** @param array<string, string> $headers */
        public function __construct(private readonly int $status = 200, public array $headers = []) {}

        public function getStatusCode(): int
        {
            return $this->status;
        }

        public function getHeaderLine(string $name): string
        {
            return $this->headers[$name] ?? '';
        }

        public function withHeader(string $name, string $value): static
        {
            $copy = clone $this;
            $copy->headers[$name] = $value;

            return $copy;
        }
    }
}
