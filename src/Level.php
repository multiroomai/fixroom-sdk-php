<?php

declare(strict_types=1);

namespace Fixroom;

/**
 * The six levels Fixroom stores, and the names PHP code tends to use for
 * them (PSR-3's `warning`, `notice`, `critical`, `alert`, `emergency`).
 */
final class Level
{
    public const TRACE = 'trace';
    public const DEBUG = 'debug';
    public const INFO = 'info';
    public const WARN = 'warn';
    public const ERROR = 'error';
    public const FATAL = 'fatal';

    /** In order, lowest first. */
    public const ALL = [self::TRACE, self::DEBUG, self::INFO, self::WARN, self::ERROR, self::FATAL];

    private const ALIASES = [
        'warning' => self::WARN,
        'notice' => self::INFO,
        'critical' => self::FATAL,
        'alert' => self::FATAL,
        'emergency' => self::FATAL,
    ];

    /** A level name as Fixroom spells it; an unknown name is `info`. */
    public static function normalize(string $level): string
    {
        $level = strtolower(trim($level));
        if (in_array($level, self::ALL, true)) {
            return $level;
        }
        return self::ALIASES[$level] ?? self::INFO;
    }

    public static function rank(string $level): int
    {
        $index = array_search(self::normalize($level), self::ALL, true);
        return $index === false ? 2 : $index;
    }

    /** Monolog's numeric levels (DEBUG 100 … EMERGENCY 600). */
    public static function fromMonolog(int $level): string
    {
        return match (true) {
            $level < 200 => self::DEBUG,
            $level < 300 => self::INFO,   // INFO, NOTICE
            $level < 400 => self::WARN,   // WARNING
            $level < 500 => self::ERROR,  // ERROR
            default => self::FATAL,       // CRITICAL, ALERT, EMERGENCY
        };
    }
}
