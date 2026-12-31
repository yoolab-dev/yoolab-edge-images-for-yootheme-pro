<?php

declare(strict_types=1);

use YooEdge\SourceGuard;

beforeEach(fn() => SourceGuard::reset());

it('allows a normal image', function () {
    expect(SourceGuard::allows(edgeTmpFile('ok.png', edgePngHeader(20, 10))))->toBeTrue();
});

it('allows exactly 100 MP and rejects more (err=9413)', function () {
    expect(SourceGuard::allows(edgeTmpFile('100mp.png', edgePngHeader(10_000, 10_000))))->toBeTrue()
        ->and(SourceGuard::allows(edgeTmpFile('110mp.png', edgePngHeader(11_000, 10_000))))->toBeFalse();
});

it('rejects AVIF by extension and by content (err=9520)', function () {
    expect(SourceGuard::allows(edgeTmpFile('a.avif', edgePngHeader(10, 10))))->toBeFalse();

    if (!function_exists('imageavif')) {
        return;
    }
    $img = imagecreatetruecolor(8, 8);
    ob_start();
    imageavif($img);
    expect(SourceGuard::allows(edgeTmpFile('renamed-avif.jpg', (string) ob_get_clean())))->toBeFalse();
});

it('rejects SVG, unreadable and missing files', function () {
    expect(SourceGuard::allows(edgeTmpFile('a.svg', '<svg/>')))->toBeFalse()
        ->and(SourceGuard::allows(edgeTmpFile('broken.jpg', 'not an image')))->toBeFalse()
        ->and(SourceGuard::allows('/nonexistent/x.jpg'))->toBeFalse();
});

it('rejects a compressed or upper-case vector file even when its content is a picture', function (string $name) {
    expect(SourceGuard::allows(edgeTmpFile($name, edgePngHeader(10, 10))))->toBeFalse();
})->with(['b.svg', 'b.svgz', 'B.SVG', 'b.AVIF']);

it('counts width times height, not one side twice', function () {
    expect(SourceGuard::allows(edgeTmpFile('wide.png', edgePngHeader(100_000, 1_000))))->toBeTrue()
        ->and(SourceGuard::allows(edgeTmpFile('tall.png', edgePngHeader(1_000, 100_001))))->toBeFalse();
});

it('allows exactly 100 MB and rejects one byte more', function () {
    $file = edgeTmpFile('heavy.png', edgePngHeader(10, 10));
    $handle = fopen($file, 'r+');
    ftruncate($handle, 104_857_600); // sparse: takes no room on the disk
    clearstatcache();
    expect(SourceGuard::allows($file))->toBeTrue();

    ftruncate($handle, 104_857_601);
    fclose($handle);
    clearstatcache();
    SourceGuard::reset();
    expect(SourceGuard::allows($file))->toBeFalse();
    unlink($file);
});

it('reads one original once per request', function () {
    $file = edgeTmpFile('once.png', edgePngHeader(10, 10));
    expect(SourceGuard::allows($file))->toBeTrue();
    unlink($file);
    expect(SourceGuard::allows($file))->toBeTrue();
    SourceGuard::reset();
    expect(SourceGuard::allows($file))->toBeFalse();
});
