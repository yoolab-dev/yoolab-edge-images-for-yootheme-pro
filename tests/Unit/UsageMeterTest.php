<?php

declare(strict_types=1);

use YooEdge\UsageMeter;

function edgeUsageDir(): string
{
    $dir = sys_get_temp_dir() . '/edge-usage-' . bin2hex(random_bytes(4));
    mkdir($dir);

    return $dir;
}

function edgeRm(string $dir): void
{
    array_map('unlink', glob($dir . '/*') ?: []);
    rmdir($dir);
}

$dec = gmmktime(12, 0, 0, 12, 11, 2026);

it('counts a size once whatever the format and quality, as Cloudflare bills', function () {
    $a = UsageMeter::key('images/a.jpg', ['width' => '600', 'height' => '400', 'fit' => 'cover', 'format' => 'webp', 'quality' => '80', 'onerror' => 'redirect']);
    $b = UsageMeter::key('/images/a.jpg', ['fit' => 'cover', 'height' => '400', 'width' => '600', 'format' => 'avif']);
    $c = UsageMeter::key('images/a.jpg', ['width' => '1024', 'height' => '400', 'fit' => 'cover']);

    expect($a)->toBe($b)->not->toBe($c)->and($a)->toMatch('/^[0-9a-f]{12}$/');
});

it('records new keys once per month and reports usage', function () use ($dec) {
    $dir = edgeUsageDir();
    try {
        expect(UsageMeter::record(['aaaaaaaaaaaa', 'bbbbbbbbbbbb'], $dir, $dec))->toBe(2)
            ->and(UsageMeter::record(['aaaaaaaaaaaa', 'cccccccccccc'], $dir, $dec))->toBe(1)
            ->and(UsageMeter::record(['aaaaaaaaaaaa'], $dir, $dec))->toBe(0)
            ->and(UsageMeter::usage($dir, $dec))->toBe(['count' => 3, 'capped' => false, 'month' => '2026-12'])
            ->and(UsageMeter::usage($dir, gmmktime(0, 0, 0, 1, 2, 2027))['count'])->toBe(0);
    } finally {
        edgeRm($dir);
    }
});

it('keeps only this month and the previous one', function () use ($dec) {
    $dir = edgeUsageDir();
    try {
        UsageMeter::record(['aaaaaaaaaaaa'], $dir, gmmktime(0, 0, 0, 10, 5, 2026));
        UsageMeter::record(['aaaaaaaaaaaa'], $dir, gmmktime(0, 0, 0, 11, 5, 2026));
        UsageMeter::record(['aaaaaaaaaaaa'], $dir, $dec);

        expect(array_map('basename', glob($dir . '/usage-*.txt') ?: []))->toBe(['usage-2026-11.txt', 'usage-2026-12.txt']);
    } finally {
        edgeRm($dir);
    }
});

it('stops at the cap', function () use ($dec) {
    $dir = edgeUsageDir();
    try {
        $keys = array_map(fn(int $i) => sprintf('%012x', $i), range(1, UsageMeter::CAP + 5));
        UsageMeter::record($keys, $dir, $dec);

        expect(UsageMeter::usage($dir, $dec))->toMatchArray(['count' => UsageMeter::CAP, 'capped' => true])
            ->and(UsageMeter::record(['ffffffffffff'], $dir, $dec))->toBe(0);
    } finally {
        edgeRm($dir);
    }
});

it('ignores lines that are not keys', function () use ($dec) {
    $dir = edgeUsageDir();
    try {
        file_put_contents(UsageMeter::file($dir, $dec), "junk\n<script>\naaaaaaaaaaaa\n");
        expect(UsageMeter::usage($dir, $dec)['count'])->toBe(1);
    } finally {
        edgeRm($dir);
    }
});

it('explains the number and warns near and over the free allowance', function () {
    $base = ['capped' => false, 'month' => '2026-12'];

    expect(UsageMeter::describe(['count' => 1234] + $base))->toContain('up to 1,234 unique')->not->toContain('Close')
        ->and(UsageMeter::describe(['count' => 4200] + $base))->toContain('Close to the free allowance')
        ->and(UsageMeter::describe(['count' => 6000] + $base))->toContain('Over the free allowance')
        ->and(UsageMeter::describe(['count' => UsageMeter::CAP, 'capped' => true, 'month' => '2026-12']))->toContain('20,000+');
});

it('names a size by the picture and its options, in any order', function () {
    expect(UsageMeter::key('/images/a.jpg', ['width' => '600', 'fit' => 'cover', 'quality' => '1', 'format' => 'webp', 'onerror' => 'redirect']))
        ->toBe(substr(hash('sha256', 'images/a.jpg?fit=cover&width=600'), 0, 12));
});

it('writes the keys of a request once, one per line, and forgets them', function () use ($dec) {
    $site = new YooEdge\Tests\Support\Site();
    try {
        $dir = $site->root . '/new/folder';
        UsageMeter::collect('aaaaaaaaaaaa', $dir);
        UsageMeter::collect('bbbbbbbbbbbb', $dir);
        UsageMeter::collect('aaaaaaaaaaaa', $dir);

        expect(UsageMeter::flush($dir . '/', $dec))->toBe(2)
            ->and(UsageMeter::flush($dir, $dec))->toBe(0)
            ->and(file_get_contents($dir . '/usage-2026-12.txt'))->toBe("aaaaaaaaaaaa\nbbbbbbbbbbbb\n")
            ->and(decoct(fileperms($dir) & 0o777))->toBe(decoct(0o755 & ~umask()));
    } finally {
        $site->close();
    }
});

it('writes nothing, not even a file, when a request had no picture', function () use ($dec) {
    $site = new YooEdge\Tests\Support\Site();
    try {
        expect(UsageMeter::flush($site->root . '/none', $dec))->toBe(0)->and(is_dir($site->root . '/none'))->toBeFalse();
    } finally {
        $site->close();
    }
});

it('adds behind what is there and takes a key that came twice once', function () use ($dec) {
    $dir = edgeUsageDir();
    try {
        UsageMeter::record(['aaaaaaaaaaaa'], $dir, $dec);
        expect(UsageMeter::record(['bbbbbbbbbbbb', 'aaaaaaaaaaaa', 'bbbbbbbbbbbb', 'cccccccccccc'], $dir, $dec))->toBe(2)
            ->and(file_get_contents(UsageMeter::file($dir, $dec)))->toBe("aaaaaaaaaaaa\nbbbbbbbbbbbb\ncccccccccccc\n");
    } finally {
        edgeRm($dir);
    }
});

it('fills up to the cap and not one more', function () use ($dec) {
    $dir = edgeUsageDir();
    try {
        $keys = array_map(fn(int $i): string => sprintf('%012x', $i), range(1, UsageMeter::CAP - 1));
        UsageMeter::record($keys, $dir, $dec);
        expect(UsageMeter::usage($dir, $dec))->toBe(['count' => 19999, 'capped' => false, 'month' => '2026-12'])
            ->and(UsageMeter::record(['aaaaaaaaaaaa', 'bbbbbbbbbbbb'], $dir, $dec))->toBe(1)
            ->and(UsageMeter::usage($dir, $dec))->toBe(['count' => 20000, 'capped' => true, 'month' => '2026-12']);
    } finally {
        edgeRm($dir);
    }
});

it('keeps the month before in January and at the end of a long month', function (int $now, array $kept) {
    $dir = edgeUsageDir();
    try {
        foreach (['2026-01', '2026-02', '2026-03', '2026-11', '2026-12'] as $month) {
            file_put_contents("{$dir}/usage-{$month}.txt", '');
        }
        file_put_contents("{$dir}/other.txt", '');
        UsageMeter::record(['aaaaaaaaaaaa'], $dir, $now);

        expect(array_map('basename', glob($dir . '/*') ?: []))->toBe(['other.txt', ...$kept]);
    } finally {
        edgeRm($dir);
    }
})->with([
    [gmmktime(12, 0, 0, 1, 31, 2027), ['usage-2026-12.txt', 'usage-2027-01.txt']],
    [gmmktime(12, 0, 0, 4, 30, 2026), ['usage-2026-03.txt', 'usage-2026-04.txt']],
]);

it('says the number in whole sentences', function (int $count, bool $capped, string $end) {
    expect(UsageMeter::describe(['count' => $count, 'capped' => $capped, 'month' => '2026-12']))->toBe(
        'Usage 2026-12 (UTC): up to ' . number_format($count) . ($capped ? '+' : '')
            . ' unique transformations on pages rendered this month (Cloudflare Free plan: 5,000/month; format and quality do not count).' . $end,
    );
})->with([
    [3999, false, ''],
    [4000, false, ' Close to the free allowance.'],
    [4999, false, ' Close to the free allowance.'],
    [5000, false, ' Over the free allowance: new sizes fall back to the original image unless the zone has Images Paid.'],
    [20000, true, ' Over the free allowance: new sizes fall back to the original image unless the zone has Images Paid.'],
]);

it('only reads when a page adds nothing new', function () use ($dec) {
    $dir = edgeUsageDir();
    try {
        UsageMeter::record(['aaaaaaaaaaaa', 'bbbbbbbbbbbb'], $dir, $dec);
        chmod(UsageMeter::file($dir, $dec), 0o444); // a write would fail here

        expect(UsageMeter::record(['bbbbbbbbbbbb'], $dir, $dec))->toBe(0);
    } finally {
        edgeRm($dir);
    }
});
