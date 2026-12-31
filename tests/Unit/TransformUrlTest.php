<?php

declare(strict_types=1);

use YooEdge\TransformUrl;

function edgeUrl(string $path): ?string
{
    $m = TransformUrl::map($path);

    return $m ? TransformUrl::build($m['options'], '/' . $m['file']) : null;
}

it('maps the operations YOOtheme emits (verified on a live zone)', function (string $in, ?string $out) {
    expect(edgeUrl($in))->toBe($out);
})->with([
    'thumbnail + webp' => ['image:/wp-content/uploads/a.jpg?thumbnail=768,512,,center,center&type=webp,85&cachekey=abc', '/cdn-cgi/image/width=768,height=512,fit=cover,format=webp,quality=80/wp-content/uploads/a.jpg'],
    'orientation flag is not a mirror' => ['image:/a.jpg?thumbnail=400,300,1,left,top&cachekey=x', '/cdn-cgi/image/width=400,height=300,fit=cover,gravity=0x0/a.jpg'],
    'fractional sizes are rounded' => ['image:/a.png?thumbnail=1366,910.6667&type=avif,85&cachekey=x', '/cdn-cgi/image/width=1366,height=911,fit=cover,format=avif,quality=85/a.png'],
    'crop with focal point' => ['image:/a.jpg?crop=200,100,right,bottom&cachekey=x', '/cdn-cgi/image/width=200,height=100,fit=crop,gravity=1x1/a.jpg'],
    'resize' => ['image:/a.jpg?resize=300,0,crop&cachekey=x', '/cdn-cgi/image/width=300,fit=scale-down/a.jpg'],
    'rotate 90 is clockwise 270' => ['image:/a.jpg?rotate=90,transparent&type=webp,80&cachekey=x', '/cdn-cgi/image/rotate=270,format=webp,quality=75/a.jpg'],
    'rotate 180' => ['image:/a.jpg?rotate=180,transparent&cachekey=x', '/cdn-cgi/image/rotate=180/a.jpg'],
    'flip both' => ['image:/a.jpg?flip=1,1&cachekey=x', '/cdn-cgi/image/flip=hv/a.jpg'],
    'jpg becomes jpeg' => ['image:/a.png?type=jpg,80&cachekey=x', '/cdn-cgi/image/format=jpeg,quality=80/a.png'],
    'webp lossless (100) is kept' => ['image:/a.png?type=webp,100&cachekey=x', '/cdn-cgi/image/format=webp,quality=100/a.png'],
    'avif quality unchanged' => ['image:/a.jpg?type=avif,75&cachekey=x', '/cdn-cgi/image/format=avif,quality=75/a.jpg'],
    'webp quality never below 1' => ['image:/a.jpg?type=webp,3&cachekey=x', '/cdn-cgi/image/format=webp,quality=1/a.jpg'],
    'cache flag is ignored' => ['image:/a.jpg?thumbnail=10,10&cachekey=x&cache=false', '/cdn-cgi/image/width=10,height=10,fit=cover/a.jpg'],
]);

it('falls back to YOOtheme for what it cannot map', function (string $in) {
    expect(TransformUrl::map($in))->toBeNull();
})->with([
    'resize with colour background' => ['image:/a.jpg?resize=300,300,ffffff&cachekey=x'],
    'rotate 45' => ['image:/a.jpg?rotate=45,transparent&cachekey=x'],
    'unknown operation' => ['image:/a.jpg?sharpen=2&cachekey=x'],
    'remote source' => ['image:/https://example.com/a.jpg?thumbnail=10,10&cachekey=x'],
    'no operations' => ['image:/a.jpg?cachekey=x'],
    'gif output' => ['image:/a.jpg?type=gif,80&cachekey=x'],
    'zero size' => ['image:/a.jpg?thumbnail=0,0&cachekey=x'],
    'array query' => ['image:/a.jpg?thumbnail[]=1&cachekey=x'],
    'not an image path' => ['/wp-content/a.jpg'],
]);

it('carries only a hexadecimal cachekey as the version', function (string $key, string $version) {
    expect(TransformUrl::map("image:/a.jpg?thumbnail=20,10&cachekey={$key}")['version'] ?? null)->toBe($version);
})->with([
    'xxh32' => ['1a2b3c4d', '1a2b3c4d'],
    'md5 (PHP < 8.1)' => ['0123456789abcdef0123456789abcdef', '0123456789abcdef0123456789abcdef'],
    'not hex' => ['x', ''],
    'injection attempt' => ['1a2b%26width%3D9000', ''],
]);

it('appends the version to the source path only when set', function () {
    expect(TransformUrl::build(['width' => '20'], '/a.jpg', 'abc123'))->toBe('/cdn-cgi/image/width=20/a.jpg?v=abc123')
        ->and(TransformUrl::build(['width' => '20'], '/a.jpg'))->toBe('/cdn-cgi/image/width=20/a.jpg');
});

it('translates every operation of YOOtheme to the options of Cloudflare', function (string $query, ?array $options) {
    expect(TransformUrl::map("image:/a.jpg?{$query}"))->toBe($options === null ? null : ['file' => 'a.jpg', 'options' => $options, 'version' => '']);
})->with([
    'width only' => ['thumbnail=600', ['width' => '600', 'fit' => 'cover']],
    'height only' => ['thumbnail=,400', ['height' => '400', 'fit' => 'cover']],
    'one pixel' => ['thumbnail=1,0', ['width' => '1', 'fit' => 'cover']],
    'one pixel high' => ['thumbnail=0,1', ['height' => '1', 'fit' => 'cover']],
    'a size with decimals is rounded, not cut' => ['thumbnail=600.5,400.4', ['width' => '601', 'height' => '400', 'fit' => 'cover']],
    'and never up' => ['thumbnail=600.4,400.5', ['width' => '600', 'height' => '401', 'fit' => 'cover']],
    'no size' => ['thumbnail=0,0', null],
    'an empty size' => ['thumbnail=', null],
    'a size that is no number' => ['thumbnail=auto,auto', null],
    'top left' => ['thumbnail=10,10,,left,top', ['width' => '10', 'height' => '10', 'fit' => 'cover', 'gravity' => '0x0']],
    'top' => ['thumbnail=10,10,,center,top', ['width' => '10', 'height' => '10', 'fit' => 'cover', 'gravity' => '0.5x0']],
    'right' => ['thumbnail=10,10,,right', ['width' => '10', 'height' => '10', 'fit' => 'cover', 'gravity' => '1x0.5']],
    'bottom right' => ['crop=10,10,right,bottom', ['width' => '10', 'height' => '10', 'fit' => 'crop', 'gravity' => '1x1']],
    'the middle needs no gravity' => ['crop=10,10,center,center', ['width' => '10', 'height' => '10', 'fit' => 'crop']],
    'an unknown place is the middle' => ['crop=10,10,somewhere,else', ['width' => '10', 'height' => '10', 'fit' => 'crop']],
    'crop without a size' => ['crop=,', null],
    'crop by height' => ['crop=,20', ['height' => '20', 'fit' => 'crop']],
    'crop by width' => ['crop=20', ['width' => '20', 'fit' => 'crop']],
    'resize' => ['resize=30,20', ['width' => '30', 'height' => '20', 'fit' => 'scale-down']],
    'resize by width' => ['resize=30', ['width' => '30', 'fit' => 'scale-down']],
    'resize by height' => ['resize=,20,crop', ['height' => '20', 'fit' => 'scale-down']],
    'resize without a size' => ['resize=,,crop', null],
    'resize with a background' => ['resize=30,20,ffffff', null],
    'flip across' => ['flip=1,', ['flip' => 'h']],
    'flip down' => ['flip=,1', ['flip' => 'v']],
    'flip both' => ['flip=1,1', ['flip' => 'hv']],
    'flip nothing' => ['resize=30&flip=,', ['width' => '30', 'fit' => 'scale-down']],
    'a quarter turn' => ['rotate=90', ['rotate' => '270']],
    'half a turn' => ['rotate=180', ['rotate' => '180']],
    'three quarters' => ['rotate=270', ['rotate' => '90']],
    'the other way' => ['rotate=-90', ['rotate' => '90']],
    'more than one turn' => ['rotate=450', ['rotate' => '270']],
    'a whole turn is none' => ['resize=30&rotate=360', ['width' => '30', 'fit' => 'scale-down']],
    'an empty turn is none' => ['resize=30&rotate=', ['width' => '30', 'fit' => 'scale-down']],
    'a slanted turn' => ['rotate=45', null],
    'a slanted turn near a quarter' => ['rotate=269', null],
    'webp, five points lower' => ['type=webp,80', ['format' => 'webp', 'quality' => '75']],
    'webp in capitals' => ['type=WEBP,80', ['format' => 'webp', 'quality' => '75']],
    'webp just below lossless' => ['type=webp,99', ['format' => 'webp', 'quality' => '94']],
    'webp without loss' => ['type=webp,100', ['format' => 'webp', 'quality' => '100']],
    'webp never below one' => ['type=webp,3', ['format' => 'webp', 'quality' => '1']],
    'webp at six' => ['type=webp,6', ['format' => 'webp', 'quality' => '1']],
    'webp at seven' => ['type=webp,7', ['format' => 'webp', 'quality' => '2']],
    'avif keeps its number' => ['type=avif,60', ['format' => 'avif', 'quality' => '60']],
    'jpeg' => ['type=jpeg,07', ['format' => 'jpeg', 'quality' => '7']],
    'jpg is jpeg' => ['type=jpg,90', ['format' => 'jpeg', 'quality' => '90']],
    'png without a quality' => ['type=png', ['format' => 'png']],
    'a quality that is no number' => ['type=png,high', ['format' => 'png']],
    'an unknown format' => ['type=bmp,80', null],
    'an empty format' => ['type=', null],
    'an unknown operation' => ['resize=30&sepia=1', null],
    'an operation given twice' => ['resize[]=30', null],
    'no operation' => ['cachekey=ab&cache=false', null],
    'a value with a second question mark' => ['resize=30?x', ['width' => '30', 'fit' => 'scale-down']],
]);

it('leaves alone what is not a local picture', function (string $path) {
    expect(TransformUrl::map($path))->toBeNull();
})->with([
    'no operations' => ['image:/a.jpg'],
    'another scheme' => ['file:/xx/a.jpg?resize=30'],
    'no file' => ['image:/?resize=30'],
    'a remote file' => ['image:/https://example.com/a.jpg?resize=30'],
]);

it('takes only a hash as the version', function (string $key, string $version) {
    expect(TransformUrl::map("image:/a.jpg?resize=30&{$key}")['version'])->toBe($version);
})->with([
    ['cachekey=1a2b', '1a2b'],
    ['cachekey=' . str_repeat('a', 64), str_repeat('a', 64)],
    ['cachekey=' . str_repeat('a', 65), ''],
    ['cachekey=x"onload', ''],
    ['cachekey=', ''],
    ['cachekey[]=ab', ''],
    ['cache=false', ''],
]);
