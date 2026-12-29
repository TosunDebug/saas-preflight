<?php
declare(strict_types=1);
namespace TosunDebug\SaasPreflight;

use Illuminate\Database\ConnectionInterface;

final class TenantAudit
{
    public function __construct(private ConnectionInterface $db) {}

    /** IDs must refer to the caller's ordered A and B probe jobs. */
    public function compare(string $firstId, string $secondId): array
    {
        $first = $this->db->table('saas_preflight_tenant_results')->where('probe_id',$firstId)->first();
        $second = $this->db->table('saas_preflight_tenant_results')->where('probe_id',$secondId)->first();
        if (!$first || !$second) return ['status'=>'incomplete'];
        if ($first->worker_id !== $second->worker_id || (int)$first->worker_pid !== (int)$second->worker_pid ||
            (int)$first->finished_monotonic_ns >= (int)$second->finished_monotonic_ns) return ['status'=>'different_worker_or_order'];
        if ($first->tenant === $second->tenant) return ['status'=>'invalid_pair'];
        if ($first->status === 'adapter_error' || $second->status === 'adapter_error') return ['status'=>'adapter_error'];
        return ['status'=>$first->status === 'ok' && $second->status === 'ok' ? 'ok' : 'mismatch',
            'first_mismatch_keys'=>json_decode($first->mismatch_keys, true, 16, JSON_THROW_ON_ERROR),
            'second_mismatch_keys'=>json_decode($second->mismatch_keys, true, 16, JSON_THROW_ON_ERROR)];
    }
}
