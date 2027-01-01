<?php

declare(strict_types=1);

use YooEdge\CustomizerField;
use YooEdge\Http;
use YooEdge\Mode;
use YooEdge\R2\Index;
use YooEdge\R2\Settings;
use YooEdge\Tests\Support\Site;
use YooEdge\ThemeVersion;

it('inserts the field right after Image URLs', function () {
    $out = CustomizerField::insert(['image_quality' => [], 'image_urls' => [], 'highlight' => []]);

    expect(array_keys($out))->toBe(['image_quality', 'image_urls', 'edge_images', 'highlight']);
});

it('is idempotent and appends when Image URLs is missing', function () {
    $once = CustomizerField::insert(['image_urls' => [], 'x' => []]);

    expect(array_keys(CustomizerField::insert($once)))->toBe(['image_urls', 'edge_images', 'x'])
        ->and(array_keys(CustomizerField::insert(['x' => []])))->toBe(['x', 'edge_images']);
});

it('offers off, test, on, cache and r2', function () {
    expect(array_values(CustomizerField::field()['options']))->toBe(['', 'test', 'on', 'cache', 'r2']);
});

it('completes a path with the site scheme and host for the zone check', function () {
    expect(CustomizerField::absolute('/wp-content/p.png', 'https://example.com/blog/'))->toBe('https://example.com/wp-content/p.png')
        ->and(CustomizerField::absolute('/p.png', 'http://localhost:8080/'))->toBe('http://localhost:8080/p.png')
        ->and(CustomizerField::absolute('https://cdn.example/p.png', 'https://example.com/'))->toBe('https://cdn.example/p.png')
        ->and(CustomizerField::absolute('/p.png', ''))->toBe('/p.png');
});

/** The name a screen reader says for the select; YOOtheme gives one to a text field only. */
it('names its select', function () {
    $field = CustomizerField::field();

    expect($field['type'])->toBe('select')
        ->and($field['attrs'])->toBe(['aria-label' => 'Edge Images'])
        ->and($field['label'])->toBe('Edge Images');
});

describe('in the customizer', function () {
    /** The fields of the panel after the plugin has added its own. */
    $fields = function (array $config = [], array $answers = [], array $stored = []): array {
        $this->asked = [];
        $this->site = new Site($config + [
            'customizer.panels.advanced.fields' => ['image_urls' => ['label' => 'Image URLs'], 'last' => []],
            CustomizerField::SITE_URL_KEY => 'https://example.com/blog/',
        ]);
        foreach ($stored as $key => $value) {
            $this->site->storage->set($key, $value);
        }
        Http::useTransport(function (string $method, string $url) use ($answers): array {
            $this->asked[] = "{$method} {$url}";

            return ($answers[$method] ?? []) + ['status' => 0, 'type' => '', 'body' => '', 'error' => ''];
        });
        new CustomizerField($this->site->config)->handle();

        return $this->site->config->get('customizer.panels.advanced.fields');
    };

    afterEach(fn() => isset($this->site) && $this->site->close());

    it('stands below the image addresses, with the state of the zone and the count', function () use ($fields) {
        $out = $fields->call($this, [], ['GET' => ['status' => 200, 'type' => 'application/json', 'body' => '{}']]);

        expect(array_keys($out))->toBe(['image_urls', 'edge_images', 'last'])
            ->and(array_keys($out['edge_images']))->toBe(['label', 'attrs', 'description', 'type', 'options'])
            ->and($out['edge_images']['description'])->toStartWith(CustomizerField::field()['description'] . ' Zone check: OK — Cloudflare transformed a test image. Usage ')
            ->toEndWith('format and quality do not count).')
            ->and($this->asked)->toBe(['GET https://example.com/cdn-cgi/image/width=1,format=json/theme/images/element-image-placeholder.png'])
            ->and($this->site->log())->toBe([]);
        $stored = $this->site->storage->get('edge_images.zone_check');
        expect($stored)->toBe(['ok' => true, 'reason' => 'Cloudflare transformed a test image', 'at' => $stored['at']])
            ->and(abs(time() - $stored['at']))->toBeLessThan(5);
    });

    it('says when cache and R2 mode cannot work', function () use ($fields) {
        expect($fields->call($this, ['app.sef' => false])['edge_images']['description'])->toStartWith(CustomizerField::field()['description'] . ' Zone check: ')
            ->toEndWith(' ' . CustomizerField::CACHE_NEEDS_PRETTY_URLS);
    });

    it('logs a zone that does not transform, and does not ask again at once', function () use ($fields) {
        $fields->call($this, [], ['GET' => ['status' => 404]]);
        expect($this->site->log())->toBe([[
            'level' => 'WARN', 'plugin' => 'edge-images', 'event' => 'zone_check_failed',
            'reason' => 'the request reached this server: turn on Image Transformations for the zone, or proxy the site through Cloudflare',
        ]]);

        new CustomizerField($this->site->config)->handle();
        expect($this->asked)->toHaveCount(1)->and($this->site->log())->toHaveCount(1);
    });

    it('asks again when what was stored is not an answer of its own', function (mixed $stored) use ($fields) {
        $fields->call($this, stored: ['edge_images.zone_check' => $stored]);

        expect($this->asked)->toHaveCount(1);
    })->with(['text' => ['x'], 'no answer' => [['reason' => 'x', 'at' => PHP_INT_MAX]], 'an answer without a time' => [['ok' => true]]]);

    it('shows only the warning below the minimum of YOOtheme Pro, and asks nobody', function () use ($fields) {
        $out = $fields->call($this, ['theme.version' => '5.0.59<b>', Mode::CONFIG_KEY => Mode::R2])['edge_images'];

        expect($out['description'])->toBe(htmlspecialchars(ThemeVersion::message('5.0.59<b>')))
            ->and($out['description'])->toContain('5.0.59&lt;b&gt;')
            ->and($out['options'])->toBe(CustomizerField::field()['options'])
            ->and($out['attrs'])->toBe(['aria-label' => 'Edge Images'])
            ->and($this->asked)->toBe([]);
    });

    it('leaves a customizer without the panel as it is', function () use ($fields) {
        $this->site = new Site(['customizer.panels.advanced.fields' => 'gone']);
        new CustomizerField($this->site->config)->handle();

        expect($this->site->config->get('customizer.panels.advanced.fields'))->toBe('gone')->and($this->site->log())->toBe([]);
    });

    it('costs only its own setting when it fails', function () {
        $this->site = new Site(['customizer.panels.advanced.fields' => ['image_urls' => []]]);
        $GLOBALS['yootheme_test'] = [];
        new CustomizerField($this->site->config)->handle();

        expect($this->site->config->get('customizer.panels.advanced.fields'))->toBe(['image_urls' => []])
            ->and($this->site->log()[0]['where'])->toBe('customizer field');
    });

    describe('with R2 selected', function () use ($fields) {
        $text = fn(array $field): string => substr($field['description'], strlen(CustomizerField::field()['description']) + 1);

        it('checks the bucket and counts what is there', function () use ($fields, $text) {
            Settings::use(edgeR2Settings());
            $out = $fields->call($this, [Mode::CONFIG_KEY => Mode::R2], ['PUT' => ['status' => 200], 'GET' => ['status' => 404]]);

            expect($text($out['edge_images']))->toBe('R2: ' . CustomizerField::r2Describe(['ok' => false, 'reason' => 'the probe was written but the public URL https://img.example.net did not serve it (HTTP 404): connect a custom domain to the bucket', 'at' => 0], 0))
                ->and($this->asked)->toHaveCount(2)
                ->and($this->site->log()[0])->toMatchArray(['event' => 'r2_check_failed'])
                ->and($this->site->log()[0]['reason'])->toStartWith('the probe was written but');
            $stored = $this->site->storage->get(CustomizerField::R2_STORAGE_KEY);
            expect(array_keys($stored))->toBe(['ok', 'reason', 'at', 'fingerprint'])
                ->and($stored['fingerprint'])->toBe(edgeR2Settings()->fingerprint());

            new CustomizerField($this->site->config)->handle();
            expect($this->asked)->toHaveCount(2);
        });

        it('keeps a good answer for an hour and a bad one for five minutes', function (bool $ok, int $age, int $requests) use ($fields) {
            Settings::use(edgeR2Settings());
            $stored = ['ok' => $ok, 'reason' => 'r', 'at' => time() - $age, 'fingerprint' => edgeR2Settings()->fingerprint()];
            $fields->call($this, [Mode::CONFIG_KEY => Mode::R2], ['PUT' => ['status' => 403]], [CustomizerField::R2_STORAGE_KEY => $stored]);

            expect($this->asked)->toHaveCount($requests);
        })->with([[true, 3590, 0], [true, 3610, 1], [false, 290, 0], [false, 310, 1]]);

        it('does not use the answer of another bucket', function () use ($fields) {
            Settings::use(edgeR2Settings());
            $stored = ['ok' => true, 'reason' => 'r', 'at' => time(), 'fingerprint' => 'other'];
            $fields->call($this, [Mode::CONFIG_KEY => Mode::R2], ['PUT' => ['status' => 403]], [CustomizerField::R2_STORAGE_KEY => $stored]);

            expect($this->asked)->toHaveCount(1);
        });

        it('says how many pictures are in the bucket', function () use ($fields, $text) {
            Settings::use(edgeR2Settings());
            $stored = ['ok' => true, 'reason' => 'OK', 'at' => time(), 'fingerprint' => edgeR2Settings()->fingerprint()];
            $fields->call($this, [Mode::CONFIG_KEY => Mode::R2], stored: [CustomizerField::R2_STORAGE_KEY => $stored]);
            Index::forSettings($this->site->root . '/theme/edge-images', edgeR2Settings())->add('aa/a.webp');
            new CustomizerField($this->site->config)->handle();

            expect($text($this->site->config->get('customizer.panels.advanced.fields')['edge_images']))
                ->toBe('R2: OK. 1 variants uploaded so far; new ones are copied after their first view.');
        });

        it('asks nobody without settings that can work', function (?Settings $settings, string $expected) use ($fields, $text) {
            Settings::use($settings);
            $out = $fields->call($this, [Mode::CONFIG_KEY => Mode::R2]);

            expect($text($out['edge_images']))->toBe($expected)
                ->and($this->asked)->toBe([])
                ->and($this->site->storage->get(CustomizerField::R2_STORAGE_KEY))->toBeNull()
                ->and($this->site->log())->toBe([]);
        })->with([
            'none' => fn() => [null, 'R2: not available on this site.'],
            'a wrong bucket' => fn() => [edgeR2Settings(['EDGE_IMAGES_R2_BUCKET' => 'X']), 'R2: not working, images stay on this server (missing or invalid: '
                . 'EDGE_IMAGES_R2_BUCKET (3-63 lowercase letters, digits, hyphens)). Set EDGE_IMAGES_R2_* in wp-config.php, the environment, or the Joomla plugin options.'],
        ]);
    });
});
