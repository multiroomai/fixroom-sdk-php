<?php

declare(strict_types=1);

namespace Fixroom;

use Psr\Log\LoggerInterface;

/**
 * A PSR-3 logger that writes to Fixroom, for libraries that take a
 * `Psr\Log\LoggerInterface`. Needs psr/log (1, 2 or 3); the rest of the SDK
 * does not.
 *
 * ```php
 * $logger = new \Fixroom\Psr3Logger();                       // through the client Fixroom::init() made
 * $logger = new \Fixroom\Psr3Logger(Fixroom::child(['module' => 'billing']));
 * ```
 *
 * `{placeholder}` in a message is replaced from the context, as PSR-3
 * describes; the context's `exception` becomes the record's exception, and
 * the rest of it its attributes.
 */
final class Psr3Logger implements LoggerInterface
{
    private readonly Logger $logger;

    public function __construct(?Logger $logger = null)
    {
        $this->logger = $logger ?? Fixroom::child();
    }

    // Untyped `$message` and a `void` return satisfy psr/log 1, 2 and 3 at once.

    public function emergency($message, array $context = []): void
    {
        $this->log('emergency', $message, $context);
    }

    public function alert($message, array $context = []): void
    {
        $this->log('alert', $message, $context);
    }

    public function critical($message, array $context = []): void
    {
        $this->log('critical', $message, $context);
    }

    public function error($message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    public function warning($message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    public function notice($message, array $context = []): void
    {
        $this->log('notice', $message, $context);
    }

    public function info($message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    public function debug($message, array $context = []): void
    {
        $this->log('debug', $message, $context);
    }

    /** @param mixed $level */
    public function log($level, $message, array $context = []): void
    {
        $text = self::interpolate(is_string($message) || $message instanceof \Stringable ? (string) $message : Serializer::normalize($message), $context);
        $this->logger->log(Level::normalize(is_string($level) ? $level : 'info'), $text, $context);
    }

    /** @param array<array-key, mixed> $context */
    private static function interpolate(mixed $message, array $context): string
    {
        $message = is_string($message) ? $message : (string) json_encode($message);
        if (!str_contains($message, '{')) {
            return $message;
        }
        $replace = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value instanceof \Stringable) {
                $replace['{' . $key . '}'] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }
        return strtr($message, $replace);
    }
}
