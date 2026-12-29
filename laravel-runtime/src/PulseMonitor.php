<?php
declare(strict_types=1);
namespace TosunDebug\SaasPreflight;

use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Throwable;

final class PulseMonitor
{
    public function __construct(private ConnectionInterface $db, private ?Queue $queue = null) {}

    /** Scheduler must call this periodically. At most one probe per channel is outstanding. */
    public function tick(string $channel, ?string $queueName = null): bool
    {
        if ($this->queue === null) throw new \LogicException('QUEUE_REQUIRED');
        if (!preg_match('/\A[A-Za-z0-9_.-]{1,80}\z/D', $channel)) throw new InvalidArgumentException('INVALID_CHANNEL');
        $now = (int) floor(microtime(true) * 1000);
        $this->db->table('saas_preflight_pulses')->insertOrIgnore(['channel'=>$channel, 'tick_at_ms'=>$now]);
        $this->db->table('saas_preflight_pulses')->where('channel', $channel)->update(['tick_at_ms'=>$now]);
        $id = bin2hex(random_bytes(16));
        $claimed = $this->db->table('saas_preflight_pulses')->where('channel', $channel)
            ->whereNull('pending_id')->update(['pending_id'=>$id, 'dispatched_at_ms'=>$now, 'dispatch_error'=>0]);
        if (!$claimed) return false;
        try {
            $this->queue->push(new PulseJob($channel, $id, $this->db->getName()), '', $queueName);
            return true;
        } catch (Throwable $e) {
            $this->db->table('saas_preflight_pulses')->where('channel', $channel)->where('pending_id', $id)
                ->update(['pending_id'=>null, 'dispatch_error'=>1]);
            throw $e;
        }
    }

    /** Reads the configured channel only. A fresh scheduler tick is not worker evidence. */
    public function status(string $channel, int $schedulerMaxMs, int $workerMaxMs, ?int $now = null): array
    {
        $row = $this->db->table('saas_preflight_pulses')->where('channel', $channel)->first();
        return self::assess($row ? (array) $row : null, $now ?? (int) floor(microtime(true) * 1000), $schedulerMaxMs, $workerMaxMs);
    }

    /** Explicit recovery requires the exact currently observed ID. Late old jobs cannot acknowledge a newer pulse. */
    public function resetPending(string $channel, string $observedId): bool
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $observedId)) throw new InvalidArgumentException('INVALID_PULSE_ID');
        return $this->db->table('saas_preflight_pulses')->where('channel',$channel)
            ->where('pending_id',$observedId)->update(['pending_id'=>null, 'completed_at_ms'=>null]) === 1;
    }

    public static function assess(?array $row, int $now, int $schedulerMaxMs, int $workerMaxMs): array
    {
        if ($schedulerMaxMs < 1 || $workerMaxMs < 1 || $now < 0) throw new InvalidArgumentException('INVALID_THRESHOLD');
        $status = 'unknown';
        if ($row !== null && isset($row['tick_at_ms'])) {
            $tick = (int) $row['tick_at_ms'];
            $dispatch = isset($row['dispatched_at_ms']) ? (int) $row['dispatched_at_ms'] : null;
            $complete = isset($row['completed_at_ms']) ? (int) $row['completed_at_ms'] : null;
            if ($tick > $now || ($dispatch !== null && $dispatch > $now) || ($complete !== null && $complete > $now)) {
                $status = 'clock_unknown';
            } elseif ($now - $tick > $schedulerMaxMs) {
                $status = 'scheduler_stale';
            } elseif (!empty($row['dispatch_error'])) {
                $status = 'dispatch_error';
            } elseif (!empty($row['pending_id'])) {
                $status = $dispatch === null ? 'unknown' : ($now - $dispatch > $workerMaxMs ? 'worker_stale' : 'pending');
            } elseif ($complete !== null && $now - $complete <= $workerMaxMs) {
                $status = 'healthy';
            }
        }
        return ['status'=>$status, 'observed_at_ms'=>$now, 'pending_id'=>$row['pending_id'] ?? null,
            'tick_at_ms'=>$row['tick_at_ms'] ?? null, 'dispatched_at_ms'=>$row['dispatched_at_ms'] ?? null,
            'completed_at_ms'=>$row['completed_at_ms'] ?? null,
            'limitations'=>['Only this channel and queue are observed. Scheduler and worker failures may overlap.']];
    }
}
