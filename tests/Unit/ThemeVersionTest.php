<?php

declare(strict_types=1);

use YooEdge\ThemeVersion;

it('refuses YOOtheme Pro below the minimum and unknown versions', function (mixed $version, bool $ok) {
    expect(ThemeVersion::supported($version))->toBe($ok);
})->with([
    ['5.0.52', false],
    ['5.0.59', false],
    ['4.5.37', false],
    ['5.0.60-beta.1', false],
    ['', false],
    [null, false],
    ['5.0.60', true],
    ['5.0.100', true],
    ['5.1.0', true],
]);

it('says which version is needed and which one runs', function (mixed $version, string $named) {
    expect(ThemeVersion::message($version))->toBe(
        "Yoolab Edge Images for YOOtheme Pro is inactive: it needs YOOtheme Pro 5.0.60 or later, and this site runs {$named}."
            . ' Older versions have critical security holes: update YOOtheme Pro.',
    );
})->with([
    ['5.0.59', '5.0.59'],
    ['', 'an unknown version'],
    [null, 'an unknown version'],
    [5, 'an unknown version'],
]);
