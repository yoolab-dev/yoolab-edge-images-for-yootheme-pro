<?php

declare(strict_types=1);

use YooEdge\OriginFallback;

it('redirects a /cdn-cgi/image/ request to its original', function (string $uri, string $target) {
    expect(OriginFallback::target($uri))->toBe($target);
})->with([
    ['/cdn-cgi/image/width=300,fit=cover,onerror=redirect/wp-content/uploads/a.jpg', '/wp-content/uploads/a.jpg'],
    ['/cdn-cgi/image/format=webp/images/headers/maple.jpg?x=1', '/images/headers/maple.jpg'],
    ['/cdn-cgi/image/width=1/sub/dir/My%20Photo.PNG', '/sub/dir/My%20Photo.PNG'],
    'a double slash stays on this site' => ['/cdn-cgi/image/w=1//evil.example/a.jpg', '/evil.example/a.jpg'],
]);

it('ignores anything that is not a safe same-site image path', function (string $uri) {
    expect(OriginFallback::target($uri))->toBeNull();
})->with([
    'other path' => ['/wp-content/uploads/a.jpg'],
    'no options segment' => ['/cdn-cgi/image/a.jpg'],
    'traversal' => ['/cdn-cgi/image/w=1/wp-content/../wp-config.jpg'],
    'encoded traversal' => ['/cdn-cgi/image/w=1/wp-content/%2e%2e/x.jpg'],
    'not an image' => ['/cdn-cgi/image/w=1/wp-config.php'],
    'backslash' => ['/cdn-cgi/image/w=1/a\\b.jpg'],
]);

it('takes the path after the options only, whatever stands in front of it', function () {
    expect(OriginFallback::target('/cdn-cgi/image/w=1///a.webp'))->toBe('/a.webp')
        ->and(OriginFallback::target('/cdn-cgi/image/w=1'))->toBeNull()
        ->and(OriginFallback::target('/cdn-cgi/image//b/a.gif'))->toBe('/b/a.gif')
        ->and(OriginFallback::target('/cdn-cgi/image/w=1/.hidden/a.avif'))->toBe('/.hidden/a.avif')
        ->and(OriginFallback::target('/cdn-cgi/image/w=1/./a.jpg'))->toBeNull()
        ->and(OriginFallback::target('/x/cdn-cgi/image/w=1/a.jpg'))->toBeNull();
});

it('logs which picture fell back and what to do, once per minute', function () {
    edgeWithLog(function (string $dir, string $log) {
        $marker = fn(): string => (string) (glob($dir . '/*.log-marker') ?: [''])[0];
        $lines = fn(): array => array_map(fn(string $l): array => json_decode((string) strstr($l, '{'), true), (array) file($log, FILE_IGNORE_NEW_LINES));

        expect(OriginFallback::log('/' . str_repeat('a', 300), [], $dir))->toBeTrue()
            ->and($lines())->toBe([[
                'level' => 'WARN', 'plugin' => 'edge-images', 'event' => 'origin_fallback',
                'path' => '/' . str_repeat('a', 199) . '…', 'hint' => 'enable Image Transformations for this zone',
            ]]);

        touch($marker(), time() - 55);
        expect(OriginFallback::log('/b.jpg', [], $dir))->toBeFalse();
        touch($marker(), time() - 60);
        clearstatcache();
        expect(OriginFallback::log('/c.jpg', [], $dir))->toBeTrue();
    });
});
