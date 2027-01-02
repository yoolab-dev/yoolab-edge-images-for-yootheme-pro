<?php
/**
 * Plugin Name: Yoolab Edge Images for YOOtheme Pro
 * Plugin URI: https://github.com/yoolab-dev/yoolab-edge-images-for-yootheme-pro
 * Description: Serves YOOtheme Pro's resized images through Cloudflare Image Transformations instead of generating them on your server. Not affiliated with YOOtheme GmbH.
 * Version: {{VERSION}}
 * Author: Yoolab
 * Author URI: https://yoolab.dev
 * License: MIT
 * License URI: https://opensource.org/license/mit
 * Text Domain: yoolab-edge-images-for-yootheme-pro
 * Domain Path: /languages
 * Requires at least: 7.2
 * Requires PHP: 8.4
 * Update URI: https://github.com/yoolab-dev/yoolab-edge-images-for-yootheme-pro
 */

defined('ABSPATH') || exit();

use YooEdge\CustomizerField;
use YooEdge\Http;
use YooEdge\Mode;
use YooEdge\OriginFallback;
use YooEdge\R2\Settings as R2Settings;
use YooEdge\Texts;
use YooEdge\ThemeVersion;
use YooEdge\Typed;
use YOOtheme\Application;
use YOOtheme\Config;

use function YOOtheme\app;

// WordPress reads the .mo file of the exact language only: German (formal), Mexican Spanish and the like get ours.
add_filter('load_textdomain_mofile', static function ($file, $domain) {
    if ($domain !== 'yoolab-edge-images-for-yootheme-pro' || !is_string($file) || is_file($file) || preg_match('/-(de|es|pt)_\w+\.mo$/D', $file, $language) !== 1) {
        return $file;
    }

    return __DIR__ . '/languages/yoolab-edge-images-for-yootheme-pro-' . ['de' => 'de_DE', 'es' => 'es_ES', 'pt' => 'pt_BR'][$language[1]] . '.mo';
}, 10, 2);

// First and on its own, so a release that breaks can still be replaced from the dashboard. Not in a WordPress.org build.
if (is_file(__DIR__ . '/modules/yooedge-wordpress/src/Updates.php')) {
    require_once __DIR__ . '/modules/yooedge-wordpress/src/Updates.php';
    (new \YooEdge\Wordpress\Updates(
        plugin_basename(__FILE__),
        'https://github.com/yoolab-dev/yoolab-edge-images-for-yootheme-pro',
        'yoolab-edge-images-for-yootheme-pro',
        'Yoolab Edge Images for YOOtheme Pro',
    ))->register();
}

// Up to 0.3.1 the plugin lived in the folder edge-images-for-yootheme-pro, so WordPress sees that copy
// as another plugin. Both must never run at once (same classes and hooks): this one waits until the
// older one is deactivated. Nothing to migrate: the setting lives in YOOtheme's theme configuration.
if (
    in_array('edge-images-for-yootheme-pro/edge-images-for-yootheme-pro.php', (array) get_option('active_plugins', []), true)
    || (is_multisite() && isset(((array) get_site_option('active_sitewide_plugins', []))['edge-images-for-yootheme-pro/edge-images-for-yootheme-pro.php']))
) {
    add_action('admin_notices', static function (): void {
        if (current_user_can('activate_plugins')) {
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                esc_html__('Yoolab Edge Images for YOOtheme Pro: the older copy of this plugin, "Edge Images for YOOtheme Pro", is still active, so this copy waits. Deactivate and delete the older copy: your settings are kept.', 'yoolab-edge-images-for-yootheme-pro'),
            );
        }
    });

    return;
}

// A fault or a damaged installation (an interrupted update) costs the plugin, never the site: images keep YOOtheme's own
// addresses. Self-contained: no class of ours can be relied on here.
$edge_images_failed = static function (string $where, \Throwable $e): void {
    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- one structured line per fault, not debug output.
    error_log('edgeimages ' . json_encode(['event' => 'failed', 'level' => 'error', 'where' => $where, 'error' => $e::class, 'message' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    add_action('admin_notices', static function (): void {
        if (current_user_can('activate_plugins')) {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                esc_html__('Yoolab Edge Images for YOOtheme Pro could not start: images keep the addresses of YOOtheme Pro. The PHP error log has the reason; installing the plugin again usually repairs it.', 'yoolab-edge-images-for-yootheme-pro'),
            );
        }
    });
};

try {
    foreach (['autoload.php', 'bootstrap.php'] as $edge_images_file) {
        // Requiring a missing file ends the request; no catch would see it.
        is_file(__DIR__ . '/modules/yooedge/' . $edge_images_file) || throw new \RuntimeException('Missing file: ' . $edge_images_file);
    }
    require_once __DIR__ . '/modules/yooedge/autoload.php';
} catch (\Throwable $e) {
    $edge_images_failed('boot', $e);

    return;
}

// A /cdn-cgi/image/ request reached WordPress: Cloudflare is not transforming. Serve the original.
add_action('plugins_loaded', static function () use ($edge_images_failed): void {
    try {
        foreach (Mode::testResponseHeaders(Typed::map($_SERVER)) as $name => $value) {
            // Page cache plugins read this constant, not Cache-Control.
            defined('DONOTCACHEPAGE') || define('DONOTCACHEPAGE', true);
            header("{$name}: {$value}");
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only a strictly matched /cdn-cgi/image/ path is used; OriginFallback::target() validates it.
        $target = OriginFallback::target(Typed::string(wp_unslash($_SERVER['REQUEST_URI'] ?? '')));

        if ($target === null) {
            return;
        }

        OriginFallback::log($target, Typed::map($_SERVER));
        nocache_headers();
        wp_safe_redirect($target, 302, 'Yoolab Edge Images for YOOtheme Pro');
    } catch (\Throwable $e) {
        $edge_images_failed('origin fallback', $e);

        return;
    }
    exit();
}, 0);

// Based on the YOOtheme Starter Plugin entry file (MIT, see NOTICE).
add_action('after_setup_theme', static function () use ($edge_images_failed): void {
    // YOOtheme Pro is not the active theme: stay inert.
    if (!class_exists(Application::class, false)) {
        return;
    }

    try {
        Application::getInstance()->load(__DIR__ . '/modules/yooedge/bootstrap.php');
        // The core checks the version itself and stays inactive; this only tells the admin why.
        $version = app(Config::class)->get(ThemeVersion::CONFIG_KEY);
        if (!ThemeVersion::supported($version)) {
            add_action('admin_notices', static function () use ($version): void {
                if (current_user_can('update_themes')) {
                    printf('<div class="notice notice-error"><p>%s</p></div>', esc_html(ThemeVersion::message($version, new Texts(get_user_locale()))));
                }
            });
        }
        app(Config::class)->set(CustomizerField::SITE_URL_KEY, home_url('/'));
        // Zone check and R2 through the WordPress HTTP API: no redirects, short timeout.
        Http::useTransport(static function (string $method, string $url, array $headers, string $body, int $timeout): array {
            $response = wp_remote_request($url, [
                'method' => $method,
                'timeout' => $timeout,
                'redirection' => 0,
                'user-agent' => $headers['User-Agent'] ?? Http::USER_AGENT,
                'headers' => array_diff_key($headers, ['User-Agent' => true]),
                'limit_response_size' => Http::MAX_BODY,
            ] + ($body === '' ? [] : ['body' => $body]));

            if (is_wp_error($response)) {
                return ['status' => 0, 'type' => '', 'body' => '', 'error' => $response->get_error_message()];
            }

            $type = wp_remote_retrieve_header($response, 'content-type');

            return [
                'status' => (int) wp_remote_retrieve_response_code($response),
                'type' => is_array($type) ? implode(', ', array_map(Typed::string(...), $type)) : $type,
                'body' => wp_remote_retrieve_body($response),
                'error' => '',
            ];
        });
        // R2 mode: constants in wp-config.php first, then environment variables. Never the theme config.
        R2Settings::use(R2Settings::resolve(
            static fn(string $name): ?string => defined($name) ? Typed::string(constant($name)) : null,
            static fn(string $name): ?string => getenv($name) ?: null,
        ));
    } catch (\Throwable $e) {
        $edge_images_failed('boot', $e);
    }
}, 20);
