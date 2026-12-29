<?php
declare(strict_types=1);
namespace TosunDebug\SaasPreflight;

use Illuminate\Console\Command;
use Throwable;

final class PulseStatusCommand extends Command
{
    protected $signature = 'saas:pulse-status {channel} {--scheduler-max-ms=120000} {--worker-max-ms=120000}';
    protected $description = 'Read observed scheduler and worker pulse state';
    public function handle(): int
    {
        try {
            $scheduler = $this->option('scheduler-max-ms'); $worker = $this->option('worker-max-ms');
            if (!ctype_digit((string)$scheduler) || !ctype_digit((string)$worker)) throw new \InvalidArgumentException();
            $db = $this->laravel['db']->connection();
            $result = (new PulseMonitor($db))->status($this->argument('channel'),(int)$scheduler,(int)$worker);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            return $result['status'] === 'healthy' ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->error('PULSE_STATUS_FAILED'); return self::FAILURE;
        }
    }
}
