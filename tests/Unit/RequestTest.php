<?php

declare(strict_types=1);

use YooEdge\CacheHeaders;
use YooEdge\Mode;
use YooEdge\R2\Index;
use YooEdge\R2\Settings;
use YooEdge\R2\Uploader;
use YooEdge\ResolveListener;
use YooEdge\Tests\Support\Site;
use YooEdge\UsageMeter;
use YOOtheme\Http\Request;
use YOOtheme\Http\Response;

/** A whole request, with YOOtheme's part of it played by tests/Support: an address asked for, a picture answered. */
const EDGE_PICTURE = 'image:/uploads/a.jpg?resize=20,10&type=webp,85&cachekey=c6d9';
const EDGE_VARIANT = 'c6/a-c6d9.webp';

/** Opens the site; the picture exists unless a test says otherwise. */
function edgeSite(array $config = []): Site
{
    $site = $GLOBALS['edge_site'] = new Site($config);
    $site->file('uploads/a.jpg', edgePngHeader(40, 20));

    return $site;
}

/** The address of a picture; YOOtheme's own answer is "native:<path>", and the plain file for a path without a scheme. */
function edgeResolve(string $path = EDGE_PICTURE, ?array &$calls = null): ?string
{
    return ResolveListener::resolve($path, ['p' => 1], true, function (string $path, array $parameters, ?bool $secure) use (&$calls): string {
        $calls[] = [$path, $parameters, $secure];

        return str_starts_with($path, 'image:/') || str_contains($path, ':') ? "native:{$path}" : "https://example.com/sub/{$path}";
    });
}

/** The answer of YOOtheme's image route, after our middleware. */
function edgeAnswer(array $query = [], string $path = '/wp-content/uploads/yootheme/cache/c6/a-c6d9.webp', int $status = 200): Response
{
    return CacheHeaders::handle(
        new Request($path, $query + ['src' => 'uploads/a.jpg', 'hash' => 'abc']),
        fn(): Response => new Response($status, ['Content-Type' => 'image/webp', 'Cache-Control' => 'max-age=600, must-revalidate']),
    );
}

afterEach(function () {
    ($GLOBALS['edge_site'] ?? null)?->close();
    unset($GLOBALS['edge_site'], $_SERVER[Mode::TEST_HEADER]);
});

describe('the address of a picture', function () {
    it('goes through Cloudflare when the plugin is on', function () {
        edgeSite([Mode::CONFIG_KEY => Mode::ON]);

        expect(edgeResolve(EDGE_PICTURE, $calls))
            ->toBe('/cdn-cgi/image/width=20,height=10,fit=scale-down,format=webp,quality=80,onerror=redirect/sub/uploads/a.jpg?v=c6d9')
            ->and($calls)->toBe([['uploads/a.jpg', [], true]]);
    });

    it('stays with YOOtheme, with everything YOOtheme was given', function (array $config, string $path) {
        edgeSite($config);

        expect(edgeResolve($path, $calls))->toBe("native:{$path}")
            ->and($calls)->toBe([[$path, ['p' => 1], true]]);
    })->with([
        'off' => [[], EDGE_PICTURE],
        'an unknown setting' => [[Mode::CONFIG_KEY => 'other'], EDGE_PICTURE],
        'in the customizer' => [[Mode::CONFIG_KEY => Mode::ON, 'app.isCustomizer' => true], EDGE_PICTURE],
        'test without its header' => [[Mode::CONFIG_KEY => Mode::TEST], EDGE_PICTURE],
        'not a picture of the image route' => [[Mode::CONFIG_KEY => Mode::ON], 'file:/uploads/a.jpg?resize=20,10'],
        'an operation Cloudflare does not have' => [[Mode::CONFIG_KEY => Mode::ON], 'image:/uploads/a.jpg?resize=20,10,ffffff'],
        'an original that is not there' => [[Mode::CONFIG_KEY => Mode::ON], 'image:/uploads/none.jpg?resize=20,10'],
    ]);

    it('goes through Cloudflare in test mode only for a request with the header', function () {
        edgeSite([Mode::CONFIG_KEY => Mode::TEST]);
        $_SERVER[Mode::TEST_HEADER] = '1';

        expect(edgeResolve())->toStartWith('/cdn-cgi/image/width=20,');
    });

    it('is never ours below the minimum of YOOtheme Pro, in no mode, and nothing is counted or changed', function (string $mode, mixed $version) {
        $site = edgeSite([Mode::CONFIG_KEY => $mode, 'theme.version' => $version]);
        Settings::use(edgeR2Settings());
        $_SERVER[Mode::TEST_HEADER] = '1';
        Index::forSettings($site->root . '/theme/edge-images', edgeR2Settings())->add(EDGE_VARIANT);

        expect(edgeResolve())->toBe('native:' . EDGE_PICTURE)
            ->and($site->config->get('~theme.image_urls'))->toBeNull()
            ->and($GLOBALS['edge_shutdown'])->toBe([]);

        // One line in the log tells the owner why, but only one who switched the plugin on.
        expect($site->log())->toBe($mode === Mode::OFF ? [] : [
            ['level' => 'WARN', 'plugin' => 'edge-images', 'event' => 'yootheme_too_old', 'version' => $version, 'minimum' => '5.0.60'],
        ]);
        edgeResolve();
        expect($site->log())->toHaveCount($mode === Mode::OFF ? 0 : 1);
    })->with([Mode::OFF, Mode::TEST, Mode::ON, Mode::CACHE, Mode::R2])->with(['5.0.59', '5.0.52', null]);

    it('keeps YOOtheme\'s address in cache mode, and asks YOOtheme for the lasting one', function (string $mode) {
        $site = edgeSite([Mode::CONFIG_KEY => $mode]);

        expect(edgeResolve())->toBe('native:' . EDGE_PICTURE)
            ->and($site->config->get('~theme.image_urls'))->toBeTrue();
    })->with([Mode::CACHE, Mode::R2]);

    it('changes nothing in cache mode on a site without readable addresses', function () {
        $site = edgeSite([Mode::CONFIG_KEY => Mode::CACHE, 'app.sef' => false]);

        expect(edgeResolve())->toBe('native:' . EDGE_PICTURE)
            ->and($site->config->get('~theme.image_urls'))->toBeNull();
    });
});

describe('a picture in the bucket', function () {
    it('is served from the bucket once it is there', function () {
        $site = edgeSite([Mode::CONFIG_KEY => Mode::R2]);
        Settings::use(edgeR2Settings());
        Index::forSettings($site->root . '/theme/edge-images', edgeR2Settings())->add(EDGE_VARIANT);

        expect(edgeResolve())->toBe('https://img.example.net/yootheme-cache/' . EDGE_VARIANT)
            ->and(Uploader::queued())->toBe([]);
    });

    it('is copied after the answer when only this server has it', function () {
        $site = edgeSite([Mode::CONFIG_KEY => Mode::R2]);
        Settings::use(edgeR2Settings());
        $log = [];
        edgeR2Transport(fn() => ['status' => 200], $log);
        $site->file('theme/cache/' . EDGE_VARIANT, 'bytes');

        expect(edgeResolve())->toBe('native:' . EDGE_PICTURE)
            ->and(Uploader::queued())->toBe([EDGE_VARIANT])
            ->and($log)->toBe([]);

        $site->finish();
        expect(array_column($log, 'url'))->toBe(['https://' . EDGE_R2_ACCOUNT . '.r2.cloudflarestorage.com/edge-test/yootheme-cache/' . EDGE_VARIANT])
            ->and($log[0]['body'])->toBe('bytes')
            ->and(Uploader::queued())->toBe([]);

        $site->newRequest();
        expect(edgeResolve())->toBe('https://img.example.net/yootheme-cache/' . EDGE_VARIANT);
    });

    it('is not asked for in the customizer, with settings that are wrong or missing, or in cache mode', function (array $config, ?Settings $settings) {
        $site = edgeSite($config);
        Settings::use($settings);
        $index = Index::forSettings($site->root . '/theme/edge-images', $settings ?? edgeR2Settings());
        $index->add(EDGE_VARIANT);

        expect(edgeResolve())->toBe('native:' . EDGE_PICTURE);
    })->with([
        'customizer' => fn() => [[Mode::CONFIG_KEY => Mode::R2, 'app.isCustomizer' => true], edgeR2Settings()],
        'wrong settings' => fn() => [[Mode::CONFIG_KEY => Mode::R2], edgeR2Settings(['EDGE_IMAGES_R2_BUCKET' => 'X'])],
        'no settings' => fn() => [[Mode::CONFIG_KEY => Mode::R2], null],
        'cache mode' => fn() => [[Mode::CONFIG_KEY => Mode::CACHE], edgeR2Settings()],
    ]);

    it('leaves a preview and a picture without a hash to YOOtheme', function (string $path) {
        $site = edgeSite([Mode::CONFIG_KEY => Mode::R2]);
        Settings::use(edgeR2Settings());
        $site->file('theme/cache/' . EDGE_VARIANT, 'bytes');

        expect(edgeResolve($path))->toBe("native:{$path}")->and(Uploader::queued())->toBe([]);
    })->with([
        'image:/uploads/a.jpg?resize=20,10&type=webp,85&cachekey=c6d9&cache=false',
        'image:/uploads/a.jpg?resize=20,10&type=webp,85&cachekey=',
        'image:/uploads/a.jpg?resize=20,10&type=webp,85',
        'image:/uploads/a.jpg',
    ]);

    it('follows a bucket that changes within one request', function () {
        $site = edgeSite([Mode::CONFIG_KEY => Mode::R2]);
        Settings::use(edgeR2Settings());
        Index::forSettings($site->root . '/theme/edge-images', edgeR2Settings())->add(EDGE_VARIANT);
        expect(edgeResolve())->toStartWith('https://img.example.net/');

        Settings::use(edgeR2Settings(['EDGE_IMAGES_R2_BUCKET' => 'other-bucket']));
        expect(edgeResolve())->toBe('native:' . EDGE_PICTURE);
    });
});

describe('the count of the month', function () {
    it('counts each size once, in every mode, after the answer', function (string $mode) {
        $site = edgeSite([Mode::CONFIG_KEY => $mode]);
        $dir = $site->root . '/theme/edge-images';

        edgeResolve();
        edgeResolve();
        edgeResolve('image:/uploads/a.jpg?resize=20,10&type=avif,60&cachekey=c6d9'); // another format is not another size
        edgeResolve('image:/uploads/a.jpg?resize=30,10&cachekey=c6d9');
        edgeResolve('image:/uploads/a.jpg?resize=30,10,ffffff&cachekey=c6d9'); // Cloudflare is not asked for this one
        expect(UsageMeter::usage($dir, time())['count'])->toBe(0);

        $site->finish();
        expect(UsageMeter::usage($dir, time())['count'])->toBe(2)
            ->and($GLOBALS['edge_shutdown'])->toHaveCount(1);
    })->with([Mode::OFF, Mode::ON, Mode::CACHE]);

    it('counts nothing in the customizer', function () {
        edgeSite([Mode::CONFIG_KEY => Mode::ON, 'app.isCustomizer' => true]);
        edgeResolve();

        expect($GLOBALS['edge_shutdown'])->toBe([]);
    });

    it('tells the log once when the count cannot be kept', function () {
        $site = edgeSite();
        $site->file('theme/edge-images', 'a file where the folder should be');
        edgeResolve();
        set_error_handler(fn(): bool => true); // mkdir() warns; PHP would log it
        try {
            $site->finish();
        } finally {
            restore_error_handler();
        }

        expect($site->log())->toBe([[
            'level' => 'WARN', 'plugin' => 'edge-images', 'event' => 'usage_meter_failed',
            'error' => 'cannot create the usage directory', 'dir' => $site->root . '/theme/edge-images',
        ]]);
    });
});

describe('the answer of the image route', function () {
    it('may be kept for a year in cache mode, without a session', function (string $mode) {
        edgeSite([Mode::CONFIG_KEY => $mode]);

        expect(edgeAnswer()->headers)->toBe(['Content-Type' => 'image/webp', 'Cache-Control' => 'public, max-age=31536000, immutable'])
            ->and($GLOBALS['edge_headers_removed'])->toBe(['Set-Cookie', 'Expires', 'Pragma']);
    })->with([Mode::CACHE, Mode::R2]);

    it('is left as YOOtheme gave it', function (array $config, int $status) {
        edgeSite($config);

        expect(edgeAnswer(status: $status)->headers['Cache-Control'])->toBe('max-age=600, must-revalidate')
            ->and($GLOBALS['edge_headers_removed'])->toBe([]);
    })->with([
        'off' => [[], 200],
        'transform mode' => [[Mode::CONFIG_KEY => Mode::ON], 200],
        'no readable addresses' => [[Mode::CONFIG_KEY => Mode::CACHE, 'app.sef' => false], 200],
        'an old YOOtheme Pro' => [[Mode::CONFIG_KEY => Mode::CACHE, 'theme.version' => '5.0.59'], 200],
        'an error' => [[Mode::CONFIG_KEY => Mode::CACHE], 404],
    ]);

    it('takes no header away when they are on their way', function () {
        edgeSite([Mode::CONFIG_KEY => Mode::CACHE]);
        $GLOBALS['edge_headers_sent'] = true;

        expect(edgeAnswer()->headers['Cache-Control'])->toBe(CacheHeaders::VALUE)
            ->and($GLOBALS['edge_headers_removed'])->toBe([]);
    });

    it('is passed on when our part fails', function () {
        $site = edgeSite([Mode::CONFIG_KEY => Mode::CACHE]);
        $GLOBALS['yootheme_test'] = [];

        expect(edgeAnswer()->headers['Cache-Control'])->toBe('max-age=600, must-revalidate')
            ->and($site->log()[0])->toMatchArray(['event' => 'failed', 'level' => 'error', 'where' => 'image response']);
    });

    it('is copied to the bucket only in R2 mode with settings that work', function (string $mode, ?Settings $settings, array $queued) {
        edgeSite([Mode::CONFIG_KEY => $mode]);
        Settings::use($settings);
        edgeAnswer();

        expect(Uploader::queued())->toBe($queued);
    })->with([
        'R2' => fn() => [Mode::R2, edgeR2Settings(), [EDGE_VARIANT]],
        'cache' => fn() => [Mode::CACHE, edgeR2Settings(), []],
        'wrong settings' => fn() => [Mode::R2, edgeR2Settings(['EDGE_IMAGES_R2_BUCKET' => 'X']), []],
        'no settings' => fn() => [Mode::R2, null, []],
    ]);

    it('reads the variant only from a path of the image cache', function (string $path, array $query, ?string $variant) {
        expect(CacheHeaders::variant($path, $query))->toBe($variant);
    })->with([
        ['/x/yootheme/cache/c6/a%20b.webp', [], 'c6/a b.webp'],
        ['/index.php', ['p' => 'cache/c6/a.webp'], 'c6/a.webp'],
        ['/index.php', ['yootheme' => 'cache/c6/a.webp'], 'c6/a.webp'],
        ['/x/yootheme/cache/c6/a.webp', ['p' => 'customizer'], 'c6/a.webp'],
        ['/x/yootheme/cache/c6/a.webp', ['p' => ['cache/']], 'c6/a.webp'],
        ['/x/yootheme/cache/c6/..%2f..%2fwp-config.php', [], null],
        ['/x/yootheme/cache/zz/a.webp', [], null],
        ['/x/yootheme/cache/c6/a.webp/more', [], null],
        ['/index.php', ['p' => 'cache/../a.webp'], null],
        ['/index.php', [], null],
    ]);

    it('counts as a picture however its type is written', function () {
        $query = ['src' => 'a.jpg', 'hash' => 'x'];

        expect(CacheHeaders::applies('GET', '/yootheme/cache/c6/a.webp', $query, 200, 'IMAGE/WebP'))->toBeTrue();
    });
});

describe('the copies to the bucket', function () {
    it('takes ten pictures per request, no more, and only variants', function () {
        $site = edgeSite();
        foreach (range(10, 21) as $i) {
            Uploader::queue("{$i}/a.webp", edgeR2Settings(), $site->root, $site->root);
        }
        Uploader::queue('../a.webp', edgeR2Settings(), $site->root, $site->root);

        expect(Uploader::queued())->toBe(array_map(fn(int $i): string => "{$i}/a.webp", range(10, 19)))
            ->and($GLOBALS['edge_shutdown'])->toHaveCount(1);
    });

    it('waits while a pause lasts, and skips what the bucket has', function () {
        $site = edgeSite();
        $settings = edgeR2Settings();
        $log = [];
        edgeR2Transport(fn() => ['status' => 200], $log);
        $index = Index::forSettings($site->root . '/base/', $settings);
        expect($index->dir())->toBe($site->root . '/base/r2-' . $settings->fingerprint());

        $index->add('aa/there.webp');
        $site->file('cache/aa/there.webp', 'x');
        $site->file('cache/aa/new.webp', 'y');
        $run = function () use ($site, $settings): void {
            Uploader::queue('aa/there.webp', $settings, $site->root . '/cache', $site->root . '/base');
            Uploader::queue('aa/new.webp', $settings, $site->root . '/cache/', $site->root . '/base');
            $site->finish();
            $site->newRequest();
        };

        touch($index->dir() . '/paused');
        $run();
        expect($log)->toBe([]);

        touch($index->dir() . '/paused', time() - 301);
        clearstatcache();
        $run();
        expect(array_column($log, 'body'))->toBe(['y']);
    });

    it('tells the log when a copy fails in the background, without a word of the credentials', function () {
        $site = edgeSite();
        $site->file('base', 'a file where the folder should be');
        Uploader::queue('aa/new.webp', edgeR2Settings(), $site->root . '/cache', $site->root . '/base');
        $site->finish();

        expect($site->log())->toBe([[
            'level' => 'WARN', 'plugin' => 'edge-images', 'event' => 'r2_upload_failed', 'reason' => 'cannot create the R2 index directory',
        ]]);
    });

    it('counts the pause down to the second', function () {
        $site = edgeSite();
        $marker = $site->file('paused', '');
        touch($marker, 1000);
        clearstatcache();

        expect(array_map(fn(int $now): int => Uploader::pausedUntil($site->root, $now), [1000, 1299, 1300, 2000]))->toBe([300, 1, 0, 0])
            ->and(Uploader::pausedUntil($site->root . '/none', 1000))->toBe(0);
    });

    it('gives each type its name and skips what is no picture, too big or empty', function () {
        $site = edgeSite();
        $log = [];
        edgeR2Transport(fn() => ['status' => 200], $log);
        $files = ['aa/empty.png', 'aa/none.png', 'aa/closed.png', 'aa/a.avif', 'aa/a.gif', 'aa/a.jpeg', 'aa/a.JPG', 'aa/a.png', 'aa/a.webp', 'aa/a.php'];
        foreach (array_slice($files, 3) as $file) {
            $site->file("cache/{$file}", $file);
        }
        $site->file('cache/aa/empty.png', '');
        chmod($site->file('cache/aa/closed.png', 'nobody may read this'), 0);

        $done = Uploader::upload($files, new YooEdge\R2\Client(edgeR2Settings(), fn() => 1), new Index($site->root . '/i'), $site->root . '/cache/', fn() => 1, fn() => 0.0);
        expect($done)->toBe(['uploaded' => 6, 'failed' => ''])
            ->and(array_map(fn(array $r): string => $r['headers']['Content-Type'], $log))
            ->toBe(['image/avif', 'image/gif', 'image/jpeg', 'image/jpeg', 'image/png', 'image/webp']);
    });

    it('copies a picture of exactly 20 MB and leaves a bigger one', function (int $bytes, int $uploaded) {
        $site = edgeSite();
        $log = [];
        edgeR2Transport(fn() => ['status' => 200], $log);
        $handle = fopen($site->file('cache/aa/big.png', ''), 'r+');
        ftruncate($handle, $bytes);
        fclose($handle);
        clearstatcache();

        $done = Uploader::upload(['aa/big.png'], new YooEdge\R2\Client(edgeR2Settings(), fn() => 1), new Index($site->root . '/i'), $site->root . '/cache', fn() => 1, fn() => 0.0);
        expect($done['uploaded'])->toBe($uploaded);
    })->with([[20_971_520, 1], [20_971_521, 0]]);

    it('stops at the first refusal, says which picture, and rests for five minutes', function (int $status, string $error, string $reason) {
        $site = edgeSite();
        $log = [];
        edgeR2Transport(fn() => ['status' => $status, 'error' => $error], $log);
        $files = ['aa/one.png', 'aa/two.png'];
        foreach ($files as $file) {
            $site->file("cache/{$file}", 'x');
        }

        $done = Uploader::upload($files, new YooEdge\R2\Client(edgeR2Settings(), fn() => 1), new Index($site->root . '/i'), $site->root . '/cache', fn() => 1000, fn() => 0.0);
        clearstatcache();
        expect($done)->toBe(['uploaded' => 0, 'failed' => $reason])
            ->and($log)->toHaveCount(1)
            ->and(Uploader::pausedUntil($site->root . '/i', 1000))->toBe(300)
            ->and($site->log())->toBe([['level' => 'WARN', 'plugin' => 'edge-images', 'event' => 'r2_upload_failed', 'reason' => $reason, 'variant' => 'aa/one.png']]);
    })->with([[0, 'timeout', 'could not reach R2: timeout'], [1, '', 'R2 answered HTTP 1'], [403, '', 'R2 answered HTTP 403']]);

    it('stops when the time is up, even when a later look at the clock says otherwise', function () {
        $site = edgeSite();
        $log = [];
        edgeR2Transport(fn() => ['status' => 200], $log);
        foreach (['one', 'two', 'three', 'four'] as $name) {
            $site->file("cache/aa/{$name}.png", $name);
        }
        $times = [0.0, 8.0, 8.1, 0.0, 0.0];
        $done = Uploader::upload(['aa/one.png', 'aa/two.png', 'aa/three.png', 'aa/four.png'], new YooEdge\R2\Client(edgeR2Settings(), fn() => 1), new Index($site->root . '/i'), $site->root . '/cache', fn() => 1, function () use (&$times): float {
            return array_shift($times);
        });

        expect($done)->toBe(['uploaded' => 1, 'failed' => ''])->and(array_column($log, 'body'))->toBe(['one']);
    });
});
