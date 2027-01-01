<?php

declare(strict_types=1);

use YooEdge\ZoneCheck;

function edgeResponse(int $status, string $type = '', string $body = '', string $error = ''): array
{
    return ['status' => $status, 'type' => $type, 'body' => $body, 'error' => $error];
}

it('builds the probe URL on the same host', function () {
    expect(ZoneCheck::probeUrl('https://example.com:8443/sub/wp-content/themes/yootheme/assets/images/p.png'))
        ->toBe('https://example.com:8443/cdn-cgi/image/width=1,format=json/sub/wp-content/themes/yootheme/assets/images/p.png')
        ->and(ZoneCheck::probeUrl('/wp-content/p.png'))->toBeNull()
        ->and(ZoneCheck::probeUrl('ftp://example.com/p.png'))->toBeNull();
});

it('passes only on 200 with a JSON object', function () {
    expect(ZoneCheck::interpret(edgeResponse(200, 'application/json', '{"width":1}'))['ok'])->toBeTrue()
        ->and(ZoneCheck::interpret(edgeResponse(200, 'image/png', 'PNG'))['ok'])->toBeFalse()
        ->and(ZoneCheck::interpret(edgeResponse(200, 'application/json', 'nope'))['ok'])->toBeFalse();
});

it('explains why it failed', function (array $response, string $needle) {
    $r = ZoneCheck::interpret($response);

    expect($r['ok'])->toBeFalse()->and($r['reason'])->toContain($needle);
})->with([
    'origin fallback redirect' => [edgeResponse(302), 'turn on Image Transformations'],
    'not found at origin' => [edgeResponse(404, 'text/html'), 'turn on Image Transformations'],
    'server error' => [edgeResponse(502), 'HTTP 502'],
    'cannot reach itself' => [edgeResponse(0, '', '', 'Connection timed out'), 'could not reach itself'],
]);

it('reuses a recent success, backs off failures, rechecks stale results', function () {
    $calls = 0;
    $get = function () use (&$calls) {
        $calls++;

        return edgeResponse(200, 'application/json', '{}');
    };

    $recent = ZoneCheck::status(['ok' => true, 'reason' => 'r', 'at' => 1000], 'https://x/cdn-cgi/image/a/b.png', $get, 1000 + 60);
    expect($recent['fresh'])->toBeFalse()->and($calls)->toBe(0);

    $backoff = ZoneCheck::status(['ok' => false, 'reason' => 'r', 'at' => 1000], 'https://x/cdn-cgi/image/a/b.png', $get, 1001);
    expect($backoff['fresh'])->toBeFalse()->and($backoff['ok'])->toBeFalse()->and($calls)->toBe(0);

    ZoneCheck::status(['ok' => false, 'reason' => 'r', 'at' => 1000], 'https://x/cdn-cgi/image/a/b.png', $get, 1000 + ZoneCheck::TTL_FAIL);
    ZoneCheck::status(['ok' => true, 'reason' => 'r', 'at' => 1000], 'https://x/cdn-cgi/image/a/b.png', $get, 1000 + ZoneCheck::TTL_OK);
    expect($calls)->toBe(2);
});

it('reports an unknown site URL without calling out', function () {
    $s = ZoneCheck::status(null, null, fn() => throw new RuntimeException('no call expected'), 5);

    expect($s)->toBe(['ok' => null, 'reason' => 'not checked: the site URL is unknown in this request', 'at' => 5, 'fresh' => false])
        ->and(ZoneCheck::describe($s))->toContain('not checked');
});

it('escapes the reason, which can quote remote data', function () {
    $text = ZoneCheck::describe(['ok' => false, 'reason' => "SSL: subject '<img src=x onerror=alert(1)>'", 'at' => 0, 'fresh' => true]);
    expect($text)->not->toContain('<img')->and($text)->toContain('&lt;img');
});

it('keeps the port, and needs a scheme, a host and a path', function (string $url, ?string $probe) {
    expect(ZoneCheck::probeUrl($url))->toBe($probe);
})->with([
    ['http://example.com/p.png', 'http://example.com/cdn-cgi/image/width=1,format=json/p.png'],
    ['http://localhost:8080//p.png', 'http://localhost:8080/cdn-cgi/image/width=1,format=json/p.png'],
    ['//example.com/p.png', null],
    ['https://example.com', null],
    ['', null],
]);

it('reads each answer in full', function (array $response, bool $ok, string $reason) {
    expect(ZoneCheck::interpret($response))->toBe(['ok' => $ok, 'reason' => $reason]);
})->with([
    [edgeResponse(200, 'Application/JSON; charset=utf-8', '{}'), true, 'Cloudflare transformed a test image'],
    [edgeResponse(200, 'application/json', '1'), false, 'unexpected answer (HTTP 200)'],
    [edgeResponse(201, 'application/json', '{}'), false, 'unexpected answer (HTTP 201)'],
    [edgeResponse(200, 'application/json', '{}', 'cut off'), false, 'the site could not reach itself (cut off)'],
    [edgeResponse(299), false, 'unexpected answer (HTTP 299)'],
    [edgeResponse(400), false, 'unexpected answer (HTTP 400)'],
    [edgeResponse(405), false, 'unexpected answer (HTTP 405)'],
    [edgeResponse(300), false, 'the request reached this server: turn on Image Transformations for the zone, or proxy the site through Cloudflare'],
    [edgeResponse(399), false, 'the request reached this server: turn on Image Transformations for the zone, or proxy the site through Cloudflare'],
    [edgeResponse(404), false, 'the request reached this server: turn on Image Transformations for the zone, or proxy the site through Cloudflare'],
]);

it('keeps a good answer for an hour and a bad one for five minutes', function (?array $cached, int $now, array $status) {
    $asked = [];
    $get = function (string $url) use (&$asked): array {
        $asked[] = $url;

        return edgeResponse(502);
    };

    expect(ZoneCheck::status($cached, 'https://x/p', $get, $now))->toBe($status)
        ->and($asked)->toBe($status['fresh'] ? ['https://x/p'] : []);
})->with([
    [['ok' => true, 'reason' => 'r', 'at' => 1000], 4599, ['ok' => true, 'reason' => 'r', 'at' => 1000, 'fresh' => false]],
    [['ok' => true, 'reason' => 'r', 'at' => 1000], 4600, ['ok' => false, 'reason' => 'unexpected answer (HTTP 502)', 'at' => 4600, 'fresh' => true]],
    [['ok' => false, 'reason' => 'r', 'at' => 1000], 1299, ['ok' => false, 'reason' => 'r', 'at' => 1000, 'fresh' => false]],
    [['ok' => false, 'reason' => 'r', 'at' => 1000], 1300, ['ok' => false, 'reason' => 'unexpected answer (HTTP 502)', 'at' => 1300, 'fresh' => true]],
    [['ok' => true], 10, ['ok' => true, 'reason' => '', 'at' => 0, 'fresh' => false]],
    [['ok' => false], 10, ['ok' => false, 'reason' => '', 'at' => 0, 'fresh' => false]],
    [['reason' => 'r', 'at' => 1000], 1001, ['ok' => false, 'reason' => 'unexpected answer (HTTP 502)', 'at' => 1001, 'fresh' => true]],
    [null, 7, ['ok' => false, 'reason' => 'unexpected answer (HTTP 502)', 'at' => 7, 'fresh' => true]],
]);

it('says it in one sentence', function (?bool $ok, string $line) {
    expect(ZoneCheck::describe(['ok' => $ok, 'reason' => "it's <so>", 'at' => 0, 'fresh' => false]))->toBe($line);
})->with([
    [true, 'Zone check: OK — it&#039;s &lt;so&gt;.'],
    [false, 'Zone check: not working — it&#039;s &lt;so&gt;.'],
    [null, 'Zone check: it&#039;s &lt;so&gt;.'],
]);
