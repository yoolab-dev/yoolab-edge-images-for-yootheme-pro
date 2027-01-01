<?php

declare(strict_types=1);

use YooEdge\Log;
use YooEdge\Mode;
use YooEdge\OriginFallback;

it('writes one line per throttle window', function () {
    edgeWithLog(function (string $dir, string $log) {
        expect(Log::warnThrottled('e', ['a' => 1], 60, $dir))->toBeTrue()
            ->and(Log::warnThrottled('e', ['a' => 2], 60, $dir))->toBeFalse()
            ->and(substr_count((string) file_get_contents($log), '"event":"e"'))->toBe(1);
    });
});

it('keeps the line when a field is not valid UTF-8', function () {
    edgeWithLog(function (string $dir, string $log) {
        Log::warn('bad', ['path' => "/a\xffb.png"]);
        expect((string) file_get_contents($log))->toContain('"event":"bad"');
    });
});

it('clips long visitor data', function () {
    expect(strlen(Log::clip(str_repeat('a', 5000))))->toBeLessThan(210);
});

it('does not log the plugin\'s own zone check', function () {
    edgeWithLog(function (string $dir) {
        expect(OriginFallback::log('/a.png', ['HTTP_USER_AGENT' => 'edge-images-zone-check'], $dir))->toBeFalse()
            ->and(OriginFallback::log('/a.png', ['HTTP_USER_AGENT' => 'curl'], $dir))->toBeTrue();
    });
});

it('keeps test-header responses out of shared caches', function () {
    expect(Mode::testResponseHeaders([]))->toBe([])
        ->and(Mode::testResponseHeaders([Mode::TEST_HEADER => '1']))->toBe(['Cache-Control' => 'private, no-store', 'Vary' => 'X-Edge-Images']);
});

it('writes one line of JSON with everything it was given', function () {
    edgeWithLog(function (string $dir, string $log) {
        Log::warn('e', ['path' => '/a/ü.png', 'n' => 3, 'level' => 'other']);
        $line = (string) file_get_contents($log);

        expect(substr_count($line, "\n"))->toBe(1)
            ->and($line)->toContain('"path":"/a/')
            ->and(json_decode((string) strstr($line, '{'), true))->toBe(['level' => 'WARN', 'plugin' => 'edge-images', 'event' => 'e', 'path' => '/a/ü.png', 'n' => 3]);
    });
});

it('replaces a broken character instead of losing the field', function () {
    edgeWithLog(function (string $dir, string $log) {
        Log::warn('bad', ['path' => "/a\xffb.png", 'number' => NAN]);

        expect(json_decode((string) strstr((string) file_get_contents($log), '{'), true))->toMatchArray(['path' => "/a\u{FFFD}b.png", 'number' => 0]);
    });
});

it('counts each event for itself, and starts again when the window is over', function () {
    edgeWithLog(function (string $dir) {
        expect(Log::warnThrottled('a', [], 60, $dir . '/'))->toBeTrue()
            ->and(Log::warnThrottled('b', [], 60, $dir))->toBeTrue();
        $markers = glob($dir . '/edge-images-*.log-marker') ?: [];
        expect($markers)->toHaveCount(2);

        foreach ([[59, false], [60, true]] as [$age, $again]) {
            array_map(fn(string $f) => touch($f, time() - $age), $markers);
            clearstatcache();
            expect(Log::warnThrottled('a', [], 60, $dir))->toBe($again);
        }
    });
});

it('cuts at the limit and shows that it cut', function () {
    expect(Log::clip('abcde', 5))->toBe('abcde')
        ->and(Log::clip('abcdef', 5))->toBe('abcde…')
        ->and(Log::clip(str_repeat('a', 200)))->toBe(str_repeat('a', 200))
        ->and(Log::clip(str_repeat('a', 201)))->toBe(str_repeat('a', 200) . '…');
});
