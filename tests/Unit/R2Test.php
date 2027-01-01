<?php

declare(strict_types=1);

use YooEdge\Http;
use YooEdge\R2\Check;
use YooEdge\R2\Client;
use YooEdge\R2\Settings;

afterEach(fn() => Http::useTransport(null));

it('takes constants first, then environment, then CMS parameters', function () {
    $s = Settings::resolve(
        fn(string $n) => $n === 'EDGE_IMAGES_R2_BUCKET' ? 'from-constant' : null,
        fn(string $n) => $n === 'EDGE_IMAGES_R2_BUCKET' ? 'from-env' : ($n === 'EDGE_IMAGES_R2_PREFIX' ? 'env/prefix/' : null),
        ['bucket' => 'from-params', 'publicUrl' => 'https://p.example/'],
    );

    expect($s->bucket)->toBe('from-constant')
        ->and($s->prefix)->toBe('env/prefix')
        ->and($s->publicUrl)->toBe('https://p.example');
});

it('lists what is missing without ever showing values', function () {
    $s = Settings::resolve(fn() => null, fn() => null, ['secretAccessKey' => 'top-secret-value', 'bucket' => 'Bad_Bucket']);
    $text = implode(' ', $s->problems());

    expect($text)->toContain('EDGE_IMAGES_R2_ACCOUNT_ID')->toContain('EDGE_IMAGES_R2_BUCKET')->toContain('EDGE_IMAGES_R2_PUBLIC_URL')
        ->not->toContain('top-secret-value')->not->toContain('EDGE_IMAGES_R2_SECRET_ACCESS_KEY')
        ->and(edgeR2Settings()->problems())->toBe([])
        ->and(print_r(edgeR2Settings(), true))->not->toContain('top-secret-value');
});

it('builds keys inside the prefix and refuses traversal', function () {
    $c = new Client(edgeR2Settings());

    expect($c->key('xx/photo-1a2b.webp'))->toBe('yootheme-cache/xx/photo-1a2b.webp')
        ->and($c->key('../etc/passwd'))->toBeNull()
        ->and($c->key('xx/../../a'))->toBeNull()
        ->and($c->key('xx\\a'))->toBeNull()
        ->and($c->publicUrl('yootheme-cache/xx/foto ação.jpg'))->toBe('https://img.example.net/yootheme-cache/xx/foto%20a%C3%A7%C3%A3o.jpg');
});

it('signs a PUT to the account endpoint with the immutable cache header', function () {
    $log = [];
    edgeR2Transport(fn() => ['status' => 200], $log);

    (new Client(edgeR2Settings(), fn() => 1765478400))->put('yootheme-cache/xx/a.webp', 'bytes', 'image/webp', 'public, max-age=31536000, immutable');

    expect($log[0]['method'])->toBe('PUT')
        ->and($log[0]['url'])->toBe('https://' . EDGE_R2_ACCOUNT . '.r2.cloudflarestorage.com/edge-test/yootheme-cache/xx/a.webp')
        ->and($log[0]['body'])->toBe('bytes')
        ->and($log[0]['headers']['x-amz-content-sha256'])->toBe(hash('sha256', 'bytes'))
        ->and($log[0]['headers']['Authorization'])->toStartWith('AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20251211/auto/s3/aws4_request')
        ->toContain('SignedHeaders=cache-control;content-type;host;x-amz-content-sha256;x-amz-date')
        ->not->toContain('top-secret-value');
});

it('passes the health check when the probe comes back through the public domain', function () {
    $log = [];
    edgeR2Transport(fn() => ['status' => 200], $log);
    $s = edgeR2Settings();
    $fetch = fn(string $url) => ['status' => 200, 'type' => 'text/plain', 'body' => 'edge-images 1000', 'error' => '', 'url' => $url];

    $r = Check::run($s, new Client($s, fn() => 1000), $fetch, 1000);

    expect($r['ok'])->toBeTrue()->and($r['reason'])->toContain('bucket edge-test')
        ->and($log[0]['url'])->toEndWith('/edge-test/yootheme-cache/.edge-images-probe.txt');
});

it('explains why the health check failed', function (array $put, array $get, string $needle) {
    $log = [];
    edgeR2Transport(fn() => $put, $log);
    $s = edgeR2Settings();

    $r = Check::run($s, new Client($s, fn() => 1000), fn() => $get + ['type' => '', 'body' => '', 'error' => ''], 1000);

    expect($r['ok'])->toBeFalse()->and($r['reason'])->toContain($needle)->not->toContain('top-secret-value');
})->with([
    'bad token' => [['status' => 403], [], 'Object Read & Write'],
    'no bucket' => [['status' => 404], [], 'bucket not found'],
    'offline' => [['status' => 0, 'error' => 'timeout'], [], 'could not reach R2 (timeout)'],
    'no custom domain' => [['status' => 200], ['status' => 404], 'connect a custom domain'],
    'stale content' => [['status' => 200], ['status' => 200, 'body' => 'other'], 'did not serve it'],
]);

it('stops before any request when settings are incomplete', function () {
    $log = [];
    edgeR2Transport(fn() => ['status' => 200], $log);
    $s = edgeR2Settings(['EDGE_IMAGES_R2_ACCOUNT_ID' => 'nope']);

    expect(Check::run($s, new Client($s), fn() => [], 1))->toBe(['ok' => false, 'reason' => 'missing or invalid: EDGE_IMAGES_R2_ACCOUNT_ID (32 hexadecimal characters)'])
        ->and($log)->toBe([]);
});

it('skips an empty constant and an empty environment variable', function () {
    $s = Settings::resolve(
        fn() => '',
        fn(string $n) => $n === 'EDGE_IMAGES_R2_BUCKET' ? 'from-env' : ' ',
        ['bucket' => 'from-params', 'publicUrl' => 'https://p.example'],
    );

    expect($s->bucket)->toBe('from-env')
        ->and($s->publicUrl)->toBe('https://p.example')
        ->and($s->prefix)->toBe(Settings::DEFAULT_PREFIX);
});

it('asks for each setting by its own name', function () {
    $s = Settings::resolve(fn(string $n) => $n, fn() => null);

    expect([$s->accountId, $s->accessKeyId, $s->secret(), $s->bucket, $s->publicUrl, $s->prefix])->toBe([
        'EDGE_IMAGES_R2_ACCOUNT_ID', 'EDGE_IMAGES_R2_ACCESS_KEY_ID', 'EDGE_IMAGES_R2_SECRET_ACCESS_KEY',
        'EDGE_IMAGES_R2_BUCKET', 'EDGE_IMAGES_R2_PUBLIC_URL', 'EDGE_IMAGES_R2_PREFIX',
    ]);
});

it('names every setting that is missing or invalid, with the form it should have', function () {
    $s = Settings::resolve(fn() => null, fn() => null, ['prefix' => 'a b']);

    expect($s->problems())->toBe([
        'EDGE_IMAGES_R2_ACCOUNT_ID (32 hexadecimal characters)',
        'EDGE_IMAGES_R2_ACCESS_KEY_ID',
        'EDGE_IMAGES_R2_SECRET_ACCESS_KEY',
        'EDGE_IMAGES_R2_BUCKET (3-63 lowercase letters, digits, hyphens)',
        'EDGE_IMAGES_R2_PUBLIC_URL (https:// custom domain of the bucket)',
        'EDGE_IMAGES_R2_PREFIX (letters, digits, . _ - and /)',
    ])->and($s->usable())->toBeFalse();
});

it('refuses a prefix that could leave its folder, and an address without https', function (string $name, string $value) {
    expect(edgeR2Settings([$name => $value])->usable())->toBeFalse();
})->with([
    ['EDGE_IMAGES_R2_PREFIX', 'a/../b'],
    ['EDGE_IMAGES_R2_PREFIX', '..'],
    ['EDGE_IMAGES_R2_PREFIX', 'a//b'],
    ['EDGE_IMAGES_R2_PREFIX', 'a?b'],
    ['EDGE_IMAGES_R2_PUBLIC_URL', 'http://img.example.net'],
    ['EDGE_IMAGES_R2_PUBLIC_URL', 'https://user@img.example.net'],
    ['EDGE_IMAGES_R2_PUBLIC_URL', 'https://img.example.net/?a=1'],
]);

it('names a bucket configuration by twelve characters that no credential changes', function () {
    $of = fn(array $over = []) => edgeR2Settings($over)->fingerprint();

    expect($of())->toBe(substr(hash('sha256', EDGE_R2_ACCOUNT . '|edge-test|https://img.example.net|yootheme-cache'), 0, 12))
        ->and(array_unique([
            $of(),
            $of(['EDGE_IMAGES_R2_ACCOUNT_ID' => str_repeat('a', 32)]),
            $of(['EDGE_IMAGES_R2_PUBLIC_URL' => 'https://other.example']),
            $of(['EDGE_IMAGES_R2_PREFIX' => 'other']),
        ]))->toHaveCount(4)
        ->and($of(['EDGE_IMAGES_R2_ACCESS_KEY_ID' => 'other']))->toBe($of());
});

it('shows a dump everything but the credentials', function () {
    expect(edgeR2Settings()->__debugInfo())->toBe([
        'bucket' => 'edge-test', 'publicUrl' => 'https://img.example.net', 'prefix' => 'yootheme-cache', 'secretAccessKey' => '[redacted]',
    ]);
});

it('refuses every key that points outside the prefix', function (string $relative) {
    expect(new Client(edgeR2Settings())->key($relative))->toBeNull();
})->with(['', '/', '.', '..', './a.webp', 'aa/..', 'aa/./b.webp', '/../a', 'aa/..\\b']);

it('keeps names with dots, and one slash in front', function () {
    expect(new Client(edgeR2Settings())->key('/aa/photo..v2.webp'))->toBe('yootheme-cache/aa/photo..v2.webp');
});

it('asks for and deletes one object, signed, without a body', function (string $method) {
    $log = [];
    edgeR2Transport(fn() => ['status' => 204], $log);

    $answer = new Client(edgeR2Settings(), fn() => 1000)->{strtolower($method)}('yootheme-cache/aa/a b.webp');

    expect($answer)->toBe(['status' => 204, 'type' => '', 'body' => '', 'error' => ''])
        ->and($log)->toHaveCount(1)
        ->and([$log[0]['method'], $log[0]['url'], $log[0]['body'], $log[0]['headers']['x-amz-content-sha256']])->toBe([
            $method, 'https://' . EDGE_R2_ACCOUNT . '.r2.cloudflarestorage.com/edge-test/yootheme-cache/aa/a%20b.webp', '', YooEdge\R2\SigV4::EMPTY_HASH,
        ]);
})->with(['HEAD', 'DELETE']);

it('writes the probe with a time of its own and reads it past every cache', function () {
    $log = $asked = [];
    edgeR2Transport(fn() => ['status' => 200], $log);
    $s = edgeR2Settings();

    $r = Check::run($s, new Client($s, fn() => 1000), function (string $url) use (&$asked): array {
        $asked[] = $url;

        return ['status' => 200, 'type' => '', 'body' => "edge-images 1000\n", 'error' => ''];
    }, 1000);

    expect($r)->toBe(['ok' => true, 'reason' => 'OK — bucket edge-test, served from https://img.example.net/yootheme-cache/'])
        ->and($asked)->toBe(['https://img.example.net/yootheme-cache/.edge-images-probe.txt?t=1000'])
        ->and([$log[0]['body'], $log[0]['headers']['Content-Type'], $log[0]['headers']['Cache-Control']])->toBe(['edge-images 1000', 'text/plain', 'no-store']);
});

it('says exactly what stopped the check', function (array $put, array $get, string $reason) {
    $log = [];
    edgeR2Transport(fn() => $put, $log);
    $s = edgeR2Settings();

    expect(Check::run($s, new Client($s, fn() => 1000), fn() => $get + ['type' => '', 'body' => '', 'error' => ''], 1000))->toBe(['ok' => false, 'reason' => $reason]);
})->with([
    [['status' => 0], [], 'could not reach R2'],
    [['status' => 0, 'error' => 'timeout'], [], 'could not reach R2 (timeout)'],
    [['status' => 401], [], 'R2 refused the token (HTTP 401): it needs Object Read & Write on this bucket'],
    [['status' => 403], [], 'R2 refused the token (HTTP 403): it needs Object Read & Write on this bucket'],
    [['status' => 404], [], 'bucket not found (HTTP 404): check the bucket name and account ID'],
    [['status' => 500], [], 'R2 answered HTTP 500 to the probe upload'],
    [['status' => 200], ['status' => 404], 'the probe was written but the public URL https://img.example.net did not serve it (HTTP 404): connect a custom domain to the bucket'],
    [['status' => 200], ['status' => 0, 'error' => 'timeout'], 'the probe was written but the public URL https://img.example.net did not serve it (HTTP 0, timeout): connect a custom domain to the bucket'],
]);

it('reads the probe without credentials', function () {
    $log = [];
    edgeR2Transport(fn() => ['status' => 200, 'body' => 'x'], $log);

    expect(Check::fetch('https://img.example.net/p'))->toBe(['status' => 200, 'body' => 'x', 'type' => '', 'error' => ''])
        ->and($log)->toBe([['method' => 'GET', 'url' => 'https://img.example.net/p', 'headers' => ['User-Agent' => 'edge-images-zone-check'], 'body' => '']]);
});
