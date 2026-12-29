<?php
declare(strict_types=1);
namespace TosunDebug\SaasPreflight;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Throwable;

final class TenantAuditJob implements ShouldQueue
{
    public function __construct(public string $id, public string $tenant, public array $expected) {
        if (!preg_match('/\A[A-Za-z0-9_.-]{1,80}\z/D', $id) ||
            !preg_match('/\A[A-Za-z0-9_.-]{1,80}\z/D', $tenant) ||
            !$expected || count($expected) > 32) throw new InvalidArgumentException('INVALID_PROBE');
        foreach ($expected as $key => $value) {
            if (!is_string($key) || !preg_match('/\A[A-Za-z0-9_.-]{1,128}\z/D', $key) ||
                !(is_string($value) || is_int($value) || is_bool($value) || $value === null) ||
                (is_string($value) && strlen($value) > 256)) throw new InvalidArgumentException('INVALID_PROBE');
        }
    }

    public function handle(TenantAdapter $adapter, ConnectionInterface $db): void
    {
        $status = 'ok'; $mismatch = [];
        try {
            $adapter->activate($this->tenant);
            $actual = $adapter->inspect(array_keys($this->expected));
            foreach ($this->expected as $key => $value) {
                if (!array_key_exists($key, $actual) || $actual[$key] !== $value) $mismatch[] = $key;
            }
            if ($mismatch) $status = 'mismatch';
        } catch (Throwable) {
            $status = 'adapter_error';
        }
        // Values and exception messages are deliberately not written to results.
        $db->table('saas_preflight_tenant_results')->insert([
            'probe_id'=>$this->id, 'tenant'=>$this->tenant, 'status'=>$status,
            'mismatch_keys'=>json_encode($mismatch, JSON_THROW_ON_ERROR), 'worker_pid'=>getmypid(),
            'worker_id'=>WorkerIdentity::id(), 'finished_monotonic_ns'=>hrtime(true),
            'finished_at_ms'=>(int) floor(microtime(true) * 1000),
        ]);
    }
}
