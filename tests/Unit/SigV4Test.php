<?php

declare(strict_types=1);

use YooEdge\R2\SigV4;

/** Re-signs a request captured from the AWS CLI (dev/sigv4-reference.sh) and compares. */
function edgeSigV4Fixture(string $name, string $body): array
{
    $d = json_decode((string) file_get_contents(__DIR__ . "/../fixtures/sigv4/{$name}.json"), true);
    $h = $d['headers'];
    preg_match('/SignedHeaders=([^,]+),/', $h['authorization'], $m);
    $time = (int) DateTimeImmutable::createFromFormat('Ymd\THis\Z', $h['x-amz-date'], new DateTimeZone('UTC'))->format('U');

    $pass = [];
    foreach (explode(';', $m[1]) as $n) {
        if (!in_array($n, ['host', 'x-amz-date', 'x-amz-content-sha256'], true)) {
            $pass[$n] = $h[$n];
        }
    }

    $signed = SigV4::sign(
        $d['method'],
        'http://' . $h['host'] . $d['path'],
        $pass,
        hash('sha256', $body),
        'AKIDEXAMPLE',
        'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
        'auto',
        $time,
    );

    return [$signed['Authorization'], $h['authorization']];
}

it('matches the AWS CLI signature for a PutObject with cache headers', function () {
    [$ours, $aws] = edgeSigV4Fixture('put-object', 'hello r2');

    expect($ours)->toBe($aws);
});

it('matches the AWS CLI signature for a key with spaces, accents and plus', function () {
    [$ours, $aws] = edgeSigV4Fixture('head-object-encoded', '');

    expect($ours)->toBe($aws);
});

it('encodes each path segment once and keeps slashes', function () {
    expect(SigV4::canonicalUri('/b/xx/foto ação+1.jpg'))->toBe('/b/xx/foto%20a%C3%A7%C3%A3o%2B1.jpg')
        ->and(SigV4::canonicalUri('/b/xx/foto%20a.jpg'))->toBe('/b/xx/foto%20a.jpg')
        ->and(SigV4::canonicalUri(''))->toBe('/');
});

it('sorts and encodes the query string', function () {
    expect(SigV4::canonicalQuery('prefix=a b&list-type=2'))->toBe('list-type=2&prefix=a%20b')
        ->and(SigV4::canonicalQuery(''))->toBe('');
});

it('sorts the same name by its value, and keeps an equals sign inside a value', function () {
    expect(SigV4::canonicalQuery('b=2&a=2&b=1&a=1'))->toBe('a=1&a=2&b=1&b=2')
        ->and(SigV4::canonicalQuery('a=x=y=z&flag'))->toBe('a=x%3Dy%3Dz&flag=');
});

/** The example "GET Object" of the AWS documentation (Signature Version 4, header based), with its published signature. */
it('signs the published example of AWS', function () {
    $sign = fn(string $method, string $url) => SigV4::sign(
        $method,
        $url,
        ['Range' => 'bytes=0-9'],
        SigV4::EMPTY_HASH,
        'AKIAIOSFODNN7EXAMPLE',
        'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
        'us-east-1',
        gmmktime(0, 0, 0, 5, 24, 2013),
    );

    expect($sign('get', 'https://examplebucket.s3.amazonaws.com/test.txt'))->toBe([
        'Range' => 'bytes=0-9',
        'x-amz-date' => '20130524T000000Z',
        'x-amz-content-sha256' => SigV4::EMPTY_HASH,
        'Authorization' => 'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, '
            . 'SignedHeaders=host;range;x-amz-content-sha256;x-amz-date, '
            . 'Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
    ]);
});

it('gives another method, path or query another signature', function () {
    $sign = fn(string $method, string $url) => SigV4::sign($method, $url, [], SigV4::EMPTY_HASH, 'id', 'secret', 'auto', 1000)['Authorization'];

    expect(array_unique([
        $sign('PUT', 'https://r2.example/b/aa/x.webp'),
        $sign('DELETE', 'https://r2.example/b/aa/x.webp'),
        $sign('PUT', 'https://r2.example/b/aa/y.webp'),
        $sign('PUT', 'https://r2.example/b/aa/x.webp?a=1'),
        $sign('PUT', 'https://r2.example:8443/b/aa/x.webp'),
    ]))->toHaveCount(5);
});

it('refuses to sign an address without a host', function () {
    expect(fn() => SigV4::sign('GET', '/only/a/path', [], '', 'id', 'secret', 'auto', 0))->toThrow(InvalidArgumentException::class);
});
