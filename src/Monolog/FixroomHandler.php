<?php

declare(strict_types=1);

namespace Fixroom\Monolog;

use Fixroom\Fixroom;
use Fixroom\Level;
use Fixroom\Logger;
use Monolog\Handler\AbstractProcessingHandler;

/**
 * Sends Monolog records to Fixroom (Monolog 2 and 3).
 *
 * ```php
 * $log = new \Monolog\Logger('app');
 * $log->pushHandler(new \Fixroom\Monolog\FixroomHandler());   // through the client Fixroom::init() made
 * $log->error('payment failed', ['exception' => $e, 'order.id' => 42]);
 * ```
 *
 * Levels map onto Fixroom's: DEBUG → debug, INFO and NOTICE → info, WARNING
 * → warn, ERROR → error, CRITICAL, ALERT and EMERGENCY → fatal. The context's
 * `exception` becomes the record's exception (a Throwable already reported,
 * by `captureException()` or Laravel's handler, is not sent again); the rest
 * of the context and `extra` become attributes, and the channel `log.logger`.
 */
class FixroomHandler extends AbstractProcessingHandler
{
    private readonly Logger $logger;

    /**
     * @param Logger|null $logger where records go; the client `Fixroom::init()` made when left out
     * @param int|string|\Monolog\Level $level the lowest level handled (Monolog's)
     */
    public function __construct(?Logger $logger = null, $level = 100, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
        $this->logger = $logger ?? Fixroom::child();
    }

    /**
     * Monolog 2 passes an array, Monolog 3 a LogRecord, which reads the same
     * keys through ArrayAccess. The untyped parameter satisfies both parents.
     *
     * @param array<string, mixed>|\Monolog\LogRecord $record
     */
    protected function write($record): void
    {
        try {
            $context = is_array($record['context'] ?? null) ? $record['context'] : [];
            $extra = is_array($record['extra'] ?? null) ? $record['extra'] : [];
            $exception = null;
            if (($context['exception'] ?? null) instanceof \Throwable) {
                $exception = $context['exception'];
                unset($context['exception']);
            }
            $attributes = array_replace($extra, $context);
            if (is_string($record['channel'] ?? null) && $record['channel'] !== '') {
                $attributes['log.logger'] = $record['channel'];
            }
            $datetime = $record['datetime'] ?? null;
            $input = [
                'level' => Level::fromMonolog((int) $record['level']),
                'message' => (string) $record['message'],
                'attributes' => $attributes,
            ];
            if ($datetime instanceof \DateTimeInterface) {
                $input['timestamp'] = (int) $datetime->format('Uv');
            }
            if ($exception !== null) {
                $input['exception'] = $exception;
            }
            $this->logger->emit($input);
        } catch (\Throwable) {
            // A logger never throws into the app.
        }
    }
}
