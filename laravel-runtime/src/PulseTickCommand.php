<?php
declare(strict_types=1);
namespace TosunDebug\SaasPreflight;

use Illuminate\Console\Command;
use Throwable;

final class PulseTickCommand extends Command
{
    protected $signature = 'saas:pulse-tick {channel} {--connection=} {--queue=}';
    protected $description = 'Record a scheduler tick and enqueue at most one queue pulse';
    public function handle(): int
    {
        try {
            $db = $this->laravel['db']->connection();
            $queue = $this->laravel['queue']->connection($this->option('connection'));
            $sent = (new PulseMonitor($db, $queue))->tick($this->argument('channel'), $this->option('queue'));
            $this->line(json_encode(['enqueued'=>$sent], JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('PULSE_TICK_FAILED'); return self::FAILURE;
        }
    }
}
