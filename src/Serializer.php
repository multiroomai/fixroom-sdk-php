<?php

declare(strict_types=1);

namespace Fixroom;

/**
 * Turning whatever an application logs into plain JSON, at the moment it is
 * logged: an object changed after `log()` must not change the record, and a
 * cycle, a resource or a `__toString()` that throws must never throw inside a
 * logger.
 *
 * @internal
 */
final class Serializer
{
    public const MAX_DEPTH = 5;
    public const MAX_KEYS = 50;
    public const MAX_STRING = 8192;
    /** Causes followed, as the JS SDK does. */
    private const MAX_CAUSES = 3;

    /**
     * @param array<int, true> $seen object ids on the current path, to cut cycles
     */
    public static function normalize(mixed $value, int $depth = 0, array $seen = []): mixed
    {
        try {
            return self::value($value, $depth, $seen);
        } catch (\Throwable) {
            return '[Unserializable]';
        }
    }

    /** @param array<int, true> $seen */
    private static function value(mixed $value, int $depth, array $seen): mixed
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return is_finite($value) ? $value : (is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF'));
        }
        if (is_string($value)) {
            return self::truncate($value);
        }
        if (is_resource($value)) {
            return 'resource(' . get_resource_type($value) . ')';
        }
        if (is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                return array_is_list($value) ? '[Array]' : '[Object]';
            }
            $output = [];
            $count = 0;
            foreach ($value as $key => $item) {
                if ($count++ >= self::MAX_KEYS) {
                    break;
                }
                $output[$key] = self::normalize($item, $depth + 1, $seen);
            }
            return $output;
        }
        if (is_object($value)) {
            return self::object($value, $depth, $seen);
        }
        // A closed resource reports itself as "resource (closed)".
        return gettype($value);
    }

    /** @param array<int, true> $seen */
    private static function object(object $value, int $depth, array $seen): mixed
    {
        if ($value instanceof \Throwable) {
            return self::throwableSummary($value);
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s.vP');
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof \UnitEnum) {
            return $value::class . '::' . $value->name;
        }
        if ($value instanceof \Closure) {
            return '[Closure]';
        }
        $id = spl_object_id($value);
        if (isset($seen[$id])) {
            return '[Circular]';
        }
        if ($depth >= self::MAX_DEPTH) {
            return '[Object]';
        }
        $seen[$id] = true;
        if ($value instanceof \JsonSerializable) {
            return self::normalize($value->jsonSerialize(), $depth, $seen);
        }
        if ($value instanceof \Stringable) {
            return self::truncate((string) $value);
        }
        // Plain data objects are worth their properties; anything else, its name.
        if ($value instanceof \stdClass || $value instanceof \ArrayObject) {
            $properties = $value instanceof \ArrayObject ? $value->getArrayCopy() : get_object_vars($value);
            $normalized = self::normalize($properties, $depth, $seen);
            return is_array($normalized) && $normalized === [] ? new \stdClass() : $normalized;
        }
        return '[' . $value::class . ']';
    }

    public static function truncate(string $value): string
    {
        if (strlen($value) <= self::MAX_STRING) {
            return $value;
        }
        if (function_exists('mb_strlen') && mb_check_encoding($value, 'UTF-8')) {
            return mb_strlen($value, 'UTF-8') > self::MAX_STRING ? mb_substr($value, 0, self::MAX_STRING, 'UTF-8') . '…' : $value;
        }
        // Bytes, then back off to a character boundary so the JSON stays valid.
        $cut = substr($value, 0, self::MAX_STRING);
        return (preg_replace('/[\x80-\xBF]*[\xC0-\xFF]?$/', '', $cut) ?? $cut) . '…';
    }

    /** `RuntimeException: bad amount`, as an attribute value. */
    public static function throwableSummary(\Throwable $error): string
    {
        $message = $error->getMessage();
        return self::truncate($message === '' ? $error::class : $error::class . ': ' . $message);
    }

    /**
     * A Throwable as the wire's `exception`: its class, its message, and its
     * trace in PHP's own `#0 file(line): call` form, starting with where it
     * was thrown, with previous exceptions appended as `Caused by: …`.
     *
     * @return array{type: string, message: string, stacktrace: string}
     */
    public static function describe(\Throwable $error): array
    {
        $stacktrace = self::trace($error);
        $cause = $error->getPrevious();
        for ($depth = 0; $cause !== null && $depth < self::MAX_CAUSES; $depth++) {
            $stacktrace .= "\nCaused by: " . self::throwableSummary($cause) . "\n" . self::trace($cause);
            $cause = $cause->getPrevious();
        }
        return [
            'type' => $error::class,
            'message' => self::truncate($error->getMessage()),
            'stacktrace' => $stacktrace,
        ];
    }

    private static function trace(\Throwable $error): string
    {
        return $error->getFile() . '(' . $error->getLine() . ")\n" . $error->getTraceAsString();
    }

    /**
     * Attributes as JSON, with the first Throwable among them lifted out as the
     * record's exception: `$log->error('payment failed', ['exception' => $e])`
     * is PSR-3's shape. The Throwable itself is left out of the attributes.
     *
     * @param array<array-key, mixed> $input
     * @return array{0: array<string, mixed>, 1: ?\Throwable}
     */
    public static function prepare(array $input): array
    {
        $exception = null;
        $raw = [];
        foreach ($input as $key => $value) {
            if ($exception === null && $value instanceof \Throwable) {
                $exception = $value;
                continue;
            }
            $raw[(string) $key] = $value;
        }
        $attributes = self::normalize($raw);
        return [is_array($attributes) ? $attributes : [], $exception];
    }
}
