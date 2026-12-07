<?php

declare(strict_types=1);

namespace Fixroom\Tests;

use Fixroom\Serializer;
use PHPUnit\Framework\TestCase;

enum Suit: string
{
    case Hearts = 'hearts';
}

enum Plain
{
    case One;
}

final class SerializerTest extends TestCase
{
    public function testScalars(): void
    {
        $this->assertSame([1, 1.5, true, null, 'NAN', 'INF', '-INF'], Serializer::normalize([1, 1.5, true, null, NAN, INF, -INF]));
    }

    public function testStringsAreCappedByCharacter(): void
    {
        $value = Serializer::normalize(str_repeat('é', 9000));
        $this->assertSame(8192 + 1, mb_strlen($value));
        $this->assertStringEndsWith('…', $value);
        $this->assertSame('short', Serializer::normalize('short'));
    }

    public function testDepthAndKeyLimits(): void
    {
        $deep = ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => 1]]]]]];
        $this->assertSame(['a' => ['b' => ['c' => ['d' => ['e' => '[Object]']]]]], Serializer::normalize($deep));
        $this->assertSame(['a' => ['b' => ['c' => ['d' => ['e' => '[Array]']]]]], Serializer::normalize(['a' => ['b' => ['c' => ['d' => ['e' => [1, 2]]]]]]));
        $this->assertCount(50, Serializer::normalize(range(1, 80)));
        $this->assertCount(50, Serializer::normalize(array_fill_keys(array_map(static fn ($i) => "k$i", range(1, 80)), 1)));
    }

    public function testObjects(): void
    {
        $date = new \DateTimeImmutable('2026-10-12 08:30:15.123456', new \DateTimeZone('UTC'));
        $json = new class () implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ['id' => 5, 'when' => new \DateTime('2026-01-01 00:00:00', new \DateTimeZone('UTC'))];
            }
        };
        $stringable = new class () {
            public function __toString(): string
            {
                return 'as text';
            }
        };
        $plain = new \stdClass();
        $plain->a = 1;
        $stream = fopen('php://memory', 'r');
        $closed = fopen('php://memory', 'r');
        fclose($closed);
        $this->assertSame([
            'date' => '2026-10-12T08:30:15.123+00:00',
            'json' => ['id' => 5, 'when' => '2026-01-01T00:00:00.000+00:00'],
            'stringable' => 'as text',
            'plain' => ['a' => 1],
            'other' => '[ArrayIterator]',
            'error' => 'RuntimeException: boom',
            'enum' => 'hearts',
            'unit' => 'Fixroom\Tests\Plain::One',
            'closure' => '[Closure]',
            'stream' => 'resource(stream)',
            'closed' => 'resource (closed)',
        ], Serializer::normalize([
            'date' => $date,
            'json' => $json,
            'stringable' => $stringable,
            'plain' => $plain,
            'other' => new \ArrayIterator([1]),
            'error' => new \RuntimeException('boom'),
            'enum' => Suit::Hearts,
            'unit' => Plain::One,
            'closure' => static fn () => 1,
            'stream' => $stream,
            'closed' => $closed,
        ]));
        fclose($stream);
    }

    public function testCyclesAndThrowingObjectsNeverThrow(): void
    {
        $a = new \stdClass();
        $a->self = $a;
        $this->assertSame(['self' => '[Circular]'], Serializer::normalize($a));

        $bad = new class () implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \RuntimeException('no');
            }
        };
        $this->assertSame(['bad' => '[Unserializable]', 'ok' => 1], Serializer::normalize(['bad' => $bad, 'ok' => 1]));

        $selfish = new class () implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ['me' => $this];
            }
        };
        $this->assertSame(['me' => '[Circular]'], Serializer::normalize($selfish));
    }

    public function testInvalidUtf8StaysEncodable(): void
    {
        $value = Serializer::normalize(str_repeat("\xff", 9000));
        $this->assertNotFalse(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public function testDescribeFollowsThreePreviousExceptions(): void
    {
        $error = new \RuntimeException('a', 0, new \RuntimeException('b', 0, new \RuntimeException('c', 0, new \RuntimeException('d', 0, new \RuntimeException('e')))));
        $described = Serializer::describe($error);
        $this->assertSame(3, substr_count($described['stacktrace'], 'Caused by: '));
        $this->assertStringNotContainsString('RuntimeException: e', $described['stacktrace']);
    }
}
