<?php
declare(strict_types=1);
namespace TosunDebug\SaasPreflight;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseManager;

final class PulseJob implements ShouldQueue
{
    public function __construct(public string $channel, public string $id, public ?string $database = null) {}
    public function handle(DatabaseManager $manager): void
    {
        $db = $manager->connection($this->database);
        $db->table('saas_preflight_pulses')->where('channel', $this->channel)
            ->where('pending_id', $this->id)->update([
                'pending_id'=>null, 'completed_at_ms'=>(int) floor(microtime(true) * 1000),
            ]);
    }
}
