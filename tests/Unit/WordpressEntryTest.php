<?php

declare(strict_types=1);

use YooEdge\CustomizerField;
use YooEdge\Http;
use YooEdge\R2\Settings;
use YOOtheme\Application;
use YOOtheme\Config;

require_once dirname(__DIR__) . '/Support/YoothemeFakes.php';
require_once dirname(__DIR__) . '/Support/WordpressFakes.php';

/** The plugin's entry file on a WordPress with YOOtheme Pro: what it hands over to the core. */
beforeEach(function () {
    $this->log = (string) tempnam(sys_get_temp_dir(), 'edgeimages');
    ini_set('error_log', $this->log);
    // The package: the entry file with the modules beside it.
    $this->package = sys_get_temp_dir() . '/edgeimages-' . bin2hex(random_bytes(4)) . '/yoolab-edge-images-for-yootheme-pro';
    mkdir($this->package, 0755, true);
    $root = dirname(__DIR__, 2);
    copy($root . '/build/wordpress/yoolab-edge-images-for-yootheme-pro.php', $this->package . '/yoolab-edge-images-for-yootheme-pro.php');
    symlink($root . '/modules', $this->package . '/modules');
    $this->start = function (string $theme = '5.0.60', array $options = []): Config {
        $config = new Config(['theme.version' => $theme]);
        $GLOBALS['yootheme_test'] = [Config::class => $config];
        $GLOBALS['wp_entry'] = ['actions' => [], 'requests' => [], 'options' => $options, 'answer' => ['code' => '200', 'body' => 'bytes', 'headers' => ['content-type' => 'image/png']]];
        Application::$loaded = [];
        require $this->package . '/yoolab-edge-images-for-yootheme-pro.php';
        foreach ($GLOBALS['wp_entry']['actions']['after_setup_theme'] ?? [] as $callback) {
            $callback();
        }

        return $config;
    };
    $this->notices = function (): string {
        ob_start();
        foreach ($GLOBALS['wp_entry']['actions']['admin_notices'] ?? [] as $callback) {
            $callback();
        }

        return (string) ob_get_clean();
    };
});
afterEach(function () {
    Http::useTransport(null);
    Settings::use(null);
    unset($GLOBALS['yootheme_test'], $GLOBALS['wp_entry']);
    unlink($this->log);
    array_map(unlink(...), array_filter(glob($this->package . '/*') ?: [], static fn(string $file): bool => is_link($file) || is_file($file)));
    rmdir($this->package);
    rmdir(dirname($this->package));
});

it('stays out of the way when its files are missing, and tells who can repair it', function () {
    unlink($this->package . '/modules');
    ($this->start)();

    expect(Application::$loaded)->toBe([])
        ->and($GLOBALS['wp_entry']['actions'])->not->toHaveKey('after_setup_theme')
        ->and(($this->notices)())->toContain('could not start')
        ->and((string) file_get_contents($this->log))->toContain('"where":"boot"')->toContain('Missing file: autoload.php');
    $GLOBALS['wp_entry']['may'] = false;
    expect(($this->notices)())->toBe('');
});

it('hands its modules, the address of the site and the settings of wp-config.php to the core', function () {
    putenv('EDGE_IMAGES_R2_BUCKET=from-the-environment');
    $config = ($this->start)();
    putenv('EDGE_IMAGES_R2_BUCKET');

    expect(Application::$loaded)->toBe([$this->package . '/modules/yooedge/bootstrap.php'])
        ->and($config->get(CustomizerField::SITE_URL_KEY))->toBe('https://site.example/')
        ->and(Settings::current()?->bucket)->toBe('from-the-environment')
        ->and(($this->notices)())->toBe('')
        ->and(file_get_contents($this->log))->toBe('');
});

it('tells an administrator that YOOtheme Pro is too old', function () {
    ($this->start)('5.0.59');
    expect(($this->notices)())->toContain('needs YOOtheme Pro 5.0.60 or later, and this site runs 5.0.59');
    $GLOBALS['wp_entry']['may'] = false;
    expect(($this->notices)())->toBe('');
});

it('waits while the copy under its old name is active', function () {
    ($this->start)('5.0.60', ['active_plugins' => ['edge-images-for-yootheme-pro/edge-images-for-yootheme-pro.php']]);

    expect(Application::$loaded)->toBe([])->and(($this->notices)())->toContain('is still active, so this copy waits');
});

it('sends its requests through WordPress, without a redirect and with a limit', function () {
    ($this->start)();
    $sent = ['timeout' => 3, 'redirection' => 0, 'user-agent' => Http::USER_AGENT, 'headers' => ['Accept' => 'application/json'], 'limit_response_size' => Http::MAX_BODY];

    // Without a body there is no "body": WordPress then keeps its own default (none).
    expect(Http::get('https://site.example/a.png'))->toBe(['status' => 200, 'type' => 'image/png', 'body' => 'bytes', 'error' => ''])
        ->and($GLOBALS['wp_entry']['requests'])->toBe([['https://site.example/a.png', ['method' => 'GET'] + $sent]]);

    Http::request('PUT', 'https://bucket.example/a', ['Content-Type' => 'image/png'], 'picture', 10);
    expect($GLOBALS['wp_entry']['requests'][1][1])->toMatchArray(['method' => 'PUT', 'timeout' => 10, 'headers' => ['Content-Type' => 'image/png'], 'body' => 'picture']);
});

it('reads an answer with two types, and one that never came', function () {
    ($this->start)();
    $GLOBALS['wp_entry']['answer']['headers']['content-type'] = ['text/plain', 'image/png'];
    expect(Http::get('https://site.example/')['type'])->toBe('text/plain, image/png');

    $GLOBALS['wp_entry']['answer'] = new EdgeRequestError('timed out');
    expect(Http::get('https://site.example/'))->toBe(['status' => 0, 'type' => '', 'body' => '', 'error' => 'timed out']);
});
