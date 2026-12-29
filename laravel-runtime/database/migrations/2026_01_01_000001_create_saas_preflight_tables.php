<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('saas_preflight_pulses', function (Blueprint $t) {
            $t->string('channel', 80)->primary(); $t->bigInteger('tick_at_ms');
            $t->string('pending_id', 32)->nullable(); $t->bigInteger('dispatched_at_ms')->nullable();
            $t->bigInteger('completed_at_ms')->nullable(); $t->boolean('dispatch_error')->default(false);
        });
        Schema::create('saas_preflight_tenant_results', function (Blueprint $t) {
            $t->string('probe_id', 80)->primary(); $t->string('tenant', 80);
            $t->string('status', 24); $t->text('mismatch_keys');
            $t->integer('worker_pid'); $t->string('worker_id',32);
            $t->bigInteger('finished_monotonic_ns'); $t->bigInteger('finished_at_ms');
        });
    }
    public function down(): void {
        Schema::dropIfExists('saas_preflight_tenant_results');
        Schema::dropIfExists('saas_preflight_pulses');
    }
};
