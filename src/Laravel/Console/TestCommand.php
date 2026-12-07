<?php

declare(strict_types=1);

namespace Fixroom\Laravel\Console;

use Fixroom\Client;
use Fixroom\Level;
use Illuminate\Console\Command;

/** `php artisan fixroom:test`: a test record and a test exception, and whether Fixroom took them. */
class TestCommand extends Command
{
    /** @var string */
    protected $signature = 'fixroom:test';

    /** @var string */
    protected $description = 'Send a test record and a test exception to Fixroom';

    public function handle(Client $client): int
    {
        if (!$client->isEnabled()) {
            $this->error('Fixroom is not configured: set FIXROOM_KEY and FIXROOM_HOST in .env, and leave FIXROOM_ENABLED unset or true.');
            return self::FAILURE;
        }
        $resource = $client->getResource();
        $this->line(sprintf('Sending to %s as service "%s" (%s).', (string) config('fixroom.host'), (string) ($resource['service.name'] ?? ''), (string) ($resource['deployment.environment'] ?? '')));
        $before = $client->stats();
        $taken = 0;
        $taken += (int) $client->emit(['level' => Level::INFO, 'message' => 'Fixroom test record from php artisan fixroom:test', 'attributes' => ['fixroom.test' => true]]);
        $taken += (int) $client->emit(['level' => Level::ERROR, 'exception' => new \RuntimeException('Fixroom test exception from php artisan fixroom:test'), 'attributes' => ['fixroom.test' => true]]);
        if ($taken === 0) {
            $this->error('Both records are below min_level (FIXROOM_MIN_LEVEL), so nothing was sent.');
            return self::FAILURE;
        }
        $empty = $client->flush(null, true);
        $after = $client->stats();
        $sent = $after['sent'] - $before['sent'];
        $dropped = $after['dropped'] - $before['dropped'];
        if ($empty && $sent >= $taken) {
            $this->info("Fixroom accepted {$sent} record(s). Find them in the project's Logs Monitoring tab.");
            return self::SUCCESS;
        }
        if ($empty && $dropped > 0) {
            $this->warn("Fixroom took the request but dropped {$dropped} record(s): the key is over its rate limit.");
            return self::FAILURE;
        }
        $this->error('Fixroom did not accept them: ' . ($client->lastError() ?? 'unknown error') . '.');
        return self::FAILURE;
    }
}
