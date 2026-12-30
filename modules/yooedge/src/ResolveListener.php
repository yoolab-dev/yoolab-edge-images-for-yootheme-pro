<?php

declare(strict_types=1);

namespace YooEdge;

use YooEdge\R2\Client;
use YooEdge\R2\Index;
use YooEdge\R2\Settings;
use YooEdge\R2\Uploader;
use YOOtheme\Config;
use YOOtheme\Event;
use YOOtheme\Image\Listener\LoadImageUrl;
use YOOtheme\Path;

use function YOOtheme\app;

/**
 * `url.resolve` listener at priority 20; YOOtheme's LoadImageUrl runs at 10 and the dispatcher
 * runs the highest priority first. Anything not mappable falls through to YOOtheme unchanged.
 */
final class ResolveListener
{
    private static ?Index $index = null;
    /** After a fault the rest of the page keeps YOOtheme's URLs: one log line per page view, not one per image. */
    private static bool $failed = false;

    /**
     * @param array<string, mixed> $parameters
     * @param callable(string, array<string, mixed>, ?bool): ?string $next
     */
    public static function resolve(string $path, array $parameters, ?bool $secure, callable $next): ?string
    {
        $url = null;

        if (!self::$failed && str_starts_with($path, TransformUrl::PREFIX)) {
            try {
                $url = self::url($path, $secure, $next);
            } catch (\Throwable $e) {
                self::$failed = true;
                Guard::log('image address', $e);
            }
        }

        return $url ?? $next($path, $parameters, $secure);
    }

    /**
     * Our address for the image, or null: YOOtheme's own.
     *
     * @param callable(string, array<string, mixed>, ?bool): ?string $next
     */
    private static function url(string $path, ?bool $secure, callable $next): ?string
    {
        $config = app(Config::class);
        $version = $config->get(ThemeVersion::CONFIG_KEY);

        if (!ThemeVersion::supported($version)) {
            if (Typed::string($config->get(Mode::CONFIG_KEY)) !== Mode::OFF) {
                Log::warnThrottled('yootheme_too_old', ['version' => is_string($version) ? Log::clip($version, 40) : null, 'minimum' => ThemeVersion::MINIMUM], 86400);
            }

            return null;
        }

        // Quota estimate, in every mode: what transform mode would ask Cloudflare for.
        if (!$config->get('app.isCustomizer')) {
            self::meter($path, self::usageDir($config));
        }

        // Cache mode: YOOtheme's "cache-friendly URLs" keep one URL per variant before and after it
        // is generated, so the page HTML and the image can both be cached.
        if (Mode::cache($config->get(Mode::CONFIG_KEY), (bool) $config->get(Mode::PRETTY_URLS_KEY))) {
            $config->set('~theme.image_urls', true);

            $settings = Settings::current();
            if (
                $settings !== null
                && Mode::r2($config->get(Mode::CONFIG_KEY), (bool) $config->get(Mode::PRETTY_URLS_KEY))
                && !$config->get('app.isCustomizer')
                && $settings->usable()
            ) {
                return self::r2($path, $settings, $config);
            }

            return null;
        }

        $active = Mode::active($config->get(Mode::CONFIG_KEY), Typed::map($_SERVER), (bool) $config->get('app.isCustomizer'));

        return $active
            ? self::rewrite(
                $path,
                static fn(string $file): string => Path::resolve('~', Typed::string(Event::emit('image.resolve|filter', $file))),
                static fn(string $file): ?string => $next($file, [], $secure),
            )
            : null;
    }

    /**
     * Next to YOOtheme's image cache, not inside it: its "Clear Cache" button empties
     * image.cacheDir and ~theme/cache, which would reset the month's count.
     */
    public static function usageDir(Config $config): string
    {
        return dirname(Path::resolve(Typed::string($config->get('image.cacheDir')))) . '/' . UsageMeter::DIR;
    }

    /** The bucket URL of a variant already uploaded; queues the upload of one that is only local. */
    private static function r2(string $path, Settings $settings, Config $config): ?string
    {
        $cacheDir = rtrim(Path::resolve(Typed::string($config->get('image.cacheDir'))), '/');
        $base = self::usageDir($config);
        $index = self::$index;
        if ($index === null || $index->dir() !== Index::forSettings($base, $settings)->dir()) {
            $index = self::$index = Index::forSettings($base, $settings);
        }
        $client = new Client($settings);

        return self::r2Url(
            $path,
            [LoadImageUrl::class, 'getCacheKey'],
            $index->has(...),
            static fn(string $relative): bool => is_file($cacheDir . '/' . $relative),
            static fn(string $relative) => Uploader::queue($relative, $settings, $cacheDir, $base),
            static fn(string $relative): string => $client->publicUrl((string) $client->key($relative)),
        );
    }

    /**
     * Pure decision, unit-tested without YOOtheme.
     *
     * @param callable(string, array<string, string>): string $cacheKey YOOtheme's variant path for (file, params)
     * @param callable(string): bool $indexed already in the bucket
     * @param callable(string): bool $exists generated locally
     * @param callable(string): mixed $queue upload after the response
     * @param callable(string): string $publicUrl
     */
    public static function r2Url(string $path, callable $cacheKey, callable $indexed, callable $exists, callable $queue, callable $publicUrl): ?string
    {
        $relative = self::variant($path, $cacheKey);

        if ($relative === null) {
            return null;
        }

        if ($indexed($relative)) {
            return $publicUrl($relative);
        }

        if ($exists($relative)) {
            $queue($relative);
        }

        return null;
    }

    /**
     * `xx/name-key.ext` for `image:/<file>?<ops>&cachekey=<key>`, as YOOtheme names it in its cache dir.
     *
     * @param callable(string, array<string, string>): string $cacheKey
     */
    public static function variant(string $path, callable $cacheKey): ?string
    {
        if (!str_starts_with($path, TransformUrl::PREFIX) || !str_contains($path, '?')) {
            return null;
        }

        [$file, $query] = explode('?', substr($path, strlen(TransformUrl::PREFIX)), 2);
        parse_str($query, $raw);
        $params = [];
        foreach ($raw as $name => $value) {
            if (is_string($value)) {
                $params[(string) $name] = $value;
            }
        }

        if (($params['cachekey'] ?? '') === '' || ($params['cache'] ?? '') === 'false') {
            return null;
        }

        $relative = $cacheKey($file, $params);

        return Index::valid($relative) ? $relative : null;
    }

    private static function meter(string $path, string $dir): void
    {
        $mapped = TransformUrl::map($path);

        if ($mapped !== null) {
            UsageMeter::collect(UsageMeter::key($mapped['file'], $mapped['options']), $dir);
        }
    }

    /**
     * Pure decision, unit-tested without YOOtheme.
     *
     * @param callable(string): string $localFile maps the image file to an absolute path
     * @param callable(string): ?string $originUrl maps the image file to its public URL
     */
    public static function rewrite(string $path, callable $localFile, callable $originUrl): ?string
    {
        $mapped = TransformUrl::map($path);

        if ($mapped === null || !SourceGuard::allows($localFile($mapped['file']))) {
            return null;
        }

        $origin = $originUrl($mapped['file']);
        $originPath = $origin ? Urls::parse($origin, PHP_URL_PATH) : null;

        if (!is_string($originPath) || $originPath === '' || $originPath === '/') {
            return null;
        }

        // Safety net for what the guard cannot see (quota exhausted, origin errors): Cloudflare
        // answers 307 to the original instead of an error.
        return TransformUrl::build($mapped['options'] + ['onerror' => 'redirect'], $originPath, $mapped['version']);
    }
}
