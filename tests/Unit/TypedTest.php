<?php

declare(strict_types=1);

use YooEdge\Typed;

it('reads a number, and nothing else, as a number', function (mixed $value, int $number) {
    expect(Typed::int($value))->toBe($number);
})->with([[5, 5], ['7', 7], ['1.9', 1], [2.9, 2], ['', 0], ['7 apples', 0], [null, 0], [true, 0], [[1], 0]]);

it('reads text, and nothing else, as text', function (mixed $value, string $text) {
    expect(Typed::string($value))->toBe($text);
})->with([['a', 'a'], [5, '5'], [true, '1'], [null, ''], [['a'], ''], [new stdClass(), ''],
    [new class implements Stringable {
        public function __toString(): string
        {
            return 'own words';
        }
    }, 'own words']]);

it('reads a list or an object as names and values', function (mixed $value, array $map) {
    expect(Typed::map($value))->toBe($map);
})->with([[['a' => 1, 'b' => [2]], ['a' => 1, 'b' => [2]]], [(object) ['a' => 1], ['a' => 1]], ['text', []], [null, []]]);
