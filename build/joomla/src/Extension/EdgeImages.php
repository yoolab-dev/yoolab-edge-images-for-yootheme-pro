<?php

declare(strict_types=1);

namespace Joomla\Plugin\System\EdgeImages\Extension;

defined('_JEXEC') or exit;

use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Event\PageCache\SetCachingEvent;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\SubscriberInterface;
use Joomla\Http\HttpFactory;
use YooEdge\CustomizerField;
use YooEdge\Guard;
use YooEdge\Http;
use YooEdge\Mode;
use YooEdge\OriginFallback;
use YooEdge\R2\Settings as R2Settings;
use YooEdge\Typed;
use YOOtheme\Application;
use YOOtheme\Config;

use function YOOtheme\app;

// Based on the YOOtheme Starter Plugin entry file (MIT, see NOTICE).
final class EdgeImages extends CMSPlugin implements SubscriberInterface
{
    /** The request carries the header of Test mode: its page differs from what other visitors get. */
    private bool $test = false;

    /** @return array<string, string> */
    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterInitialise' => 'onAfterInitialise',
            // Dispatched by Joomla's page cache plugin before it serves or stores a page. It does not read Cache-Control.
            'onPageCacheSetCaching' => 'onPageCacheSetCaching',
        ];
    }

    public function onPageCacheSetCaching(SetCachingEvent $event): void
    {
        if ($this->test) {
            $event->addResult(false);
        }
    }

    /** A fault or a damaged installation (an interrupted update) costs the plugin: images keep YOOtheme's own addresses. */
    public function onAfterInitialise(): void
    {
        try {
            $module = dirname(__DIR__, 2) . '/modules/yooedge';
            foreach (['autoload.php', 'bootstrap.php'] as $file) {
                // Requiring a missing file ends the request; no catch would see it.
                is_file("{$module}/{$file}") || throw new \RuntimeException('Missing file: ' . $file);
            }
            require_once $module . '/autoload.php';

            Guard::run('origin fallback', $this->answerFallback(...));
            $this->boot($module);
        } catch (\Throwable $e) {
            // Self-contained: no class of ours can be relied on here.
            error_log('edgeimages ' . json_encode(['event' => 'failed', 'level' => 'error', 'where' => 'boot', 'error' => $e::class, 'message' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }

    private function answerFallback(): void
    {
        $app = $this->getApplication();
        if (!$app instanceof CMSApplication || !$app->isClient('site')) {
            return;
        }

        foreach (Mode::testResponseHeaders(Typed::map($_SERVER)) as $name => $value) {
            $this->test = true;
            $app->setHeader($name, $value, true);
        }

        // A /cdn-cgi/image/ request reached Joomla (needs URL rewriting on): Cloudflare is not
        // transforming. Serve the original instead of an error page.
        $target = OriginFallback::target(Typed::string($_SERVER['REQUEST_URI'] ?? ''));

        if ($target !== null) {
            OriginFallback::log($target, Typed::map($_SERVER));
            $app->setHeader('Cache-Control', 'no-store', true);
            $app->redirect($target, 302);
        }
    }

    private function boot(string $module): void
    {
        // YOOtheme Pro is not installed: stay inert.
        if (!class_exists(Application::class, false)) {
            return;
        }

        Application::getInstance()->load($module . '/bootstrap.php');
        // Uri::root() is the site root also in the administrator, where the customizer runs.
        app(Config::class)->set(CustomizerField::SITE_URL_KEY, Uri::root());
        Http::useTransport([self::class, 'request']);
        // R2 mode: environment variables first, then this plugin's parameters. Never the theme config.
        R2Settings::use(R2Settings::resolve(
            static fn(string $name): ?string => null,
            static fn(string $name): ?string => getenv($name) ?: null,
            $this->r2Params(),
        ));
    }

    /** @return array<string, string> */
    private function r2Params(): array
    {
        $params = [];
        foreach (array_keys(R2Settings::NAMES) as $key) {
            $params[$key] = Typed::string($this->params->get('r2_' . $key, ''));
        }

        return $params;
    }

    /**
     * Zone check and R2 through Joomla's HTTP client: no redirects, short timeout.
     *
     * @param array<string, string> $headers
     * @return array{status: int, type: string, body: string, error: string}
     */
    public static function request(string $method, string $url, array $headers, string $body, int $timeout): array
    {
        try {
            $http = (new HttpFactory())->getHttp(['follow_location' => false]);
            $response = match ($method) {
                'GET' => $http->get($url, $headers, $timeout),
                'HEAD' => $http->head($url, $headers, $timeout),
                'PUT' => $http->put($url, $body, $headers, $timeout),
                'DELETE' => $http->delete($url, $headers, $timeout),
                default => throw new \InvalidArgumentException("unsupported method {$method}"),
            };
        } catch (\Throwable $e) {
            return ['status' => 0, 'type' => '', 'body' => '', 'error' => $e->getMessage()];
        }

        return [
            'status' => $response->getStatusCode(),
            'type' => $response->getHeaderLine('Content-Type'),
            'body' => (string) $response->getBody(),
            'error' => '',
        ];
    }
}
