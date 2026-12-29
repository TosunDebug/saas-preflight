<?php
declare(strict_types=1);
namespace TosunDebug\SaasPreflight;

use Illuminate\Console\Command;
use Throwable;

final class PulseResetCommand extends Command
{
    protected $signature = 'saas:pulse-reset {channel} {pending-id}';
    protected $description = 'Explicitly clear only the observed pending probe ID';
    public function handle(): int
    {
        try {
            $db = $this->laravel['db']->connection();
            $reset = (new PulseMonitor($db))->resetPending($this->argument('channel'),$this->argument('pending-id'));
            $this->line(json_encode(['reset'=>$reset], JSON_THROW_ON_ERROR));
            return $reset ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->error('PULSE_RESET_FAILED'); return self::FAILURE;
        }
    }
}
