<?php
declare(strict_types=1);
require __DIR__.'/../vendor/autoload.php';

use Illuminate\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Queue\WorkerOptions;
use Psr\Log\NullLogger;
use TosunDebug\SaasPreflight\PulseJob;
use TosunDebug\SaasPreflight\PulseMonitor;
use TosunDebug\SaasPreflight\SchedulePreview;
use TosunDebug\SaasPreflight\TenantAdapter;
use TosunDebug\SaasPreflight\TenantAudit;
use TosunDebug\SaasPreflight\TenantAuditJob;

function eq(mixed $expected, mixed $actual, string $label): void {
    if ($actual !== $expected) throw new RuntimeException($label.' '.json_encode([$expected,$actual]));
}
function yes(bool $condition, string $label): void { if (!$condition) throw new RuntimeException($label); }

// DST gaps and repeated local times are distinct UTC minutes.
$spring=SchedulePreview::compare('30 1 * * *',['01:30'],'Europe/London','2026-03-29','2026-03-29');
eq(['2026-03-29 01:30'],$spring['missing'],'spring gap');
$fall=SchedulePreview::compare('30 1 * * *',['01:30'],'Europe/London','2026-10-25','2026-10-25');
eq(2,count($fall['repeated'][0]['occurrences']),'fall duplicate');
yes($fall['repeated'][0]['occurrences'][0]['utc'] !== $fall['repeated'][0]['occurrences'][1]['utc'],'fall instants');
$utc=SchedulePreview::compare('0 7 * * *',['07:00'],'UTC','2026-03-29','2026-03-29');
eq([], $utc['missing'],'UTC control');eq([], $utc['repeated'],'UTC no repeat');
$santiago=SchedulePreview::compare('0 9 * * *',['09:00'],'America/Santiago','2024-09-08','2024-09-09');
eq(['2024-09-08 09:00','2024-09-09 09:00'],array_column($santiago['occurrences'],'local'),'midnight DST inclusive dates');
eq([], $santiago['extra'],'second date is not extra');
eq([], $santiago['missing'],'both dates matched');
$santiagoMissing=SchedulePreview::compare('0 8 * * *',['09:00'],'America/Santiago','2024-09-08','2024-09-09');
eq(['2024-09-08 09:00','2024-09-09 09:00'],$santiagoMissing['missing'],'missing second day is reported');
$samoa=SchedulePreview::compare('0 9 * * *',['09:00'],'Pacific/Apia','2011-12-30','2011-12-30');
eq(['2011-12-30 09:00'],$samoa['missing'],'skipped local calendar date');
$pairs=SchedulePreview::compare('35,40 10,15 * * *',['10:35','15:40'],'UTC','2026-01-01','2026-01-01');
eq(['10:40','15:35'],array_map(fn($x)=>substr($x['local'],-5),$pairs['extra']),'extra cross pairs');
try { SchedulePreview::compare('* * * * *',['25:99'],'UTC','2026-01-01','2026-01-01'); throw new RuntimeException('invalid accepted'); }
catch (InvalidArgumentException) {}

// Fixed observations show which process is missing, with no evidence reported healthy.
$row=['tick_at_ms'=>9000,'dispatched_at_ms'=>8000,'completed_at_ms'=>7000,'pending_id'=>'x'];
eq('worker_stale',PulseMonitor::assess($row,10000,2000,1000)['status'],'worker stale');
eq('scheduler_stale',PulseMonitor::assess($row,12000,2000,1000)['status'],'scheduler stale');
eq('unknown',PulseMonitor::assess(null,10000,2000,1000)['status'],'missing observation');
eq('clock_unknown',PulseMonitor::assess($row,8500,2000,1000)['status'],'future observation');
eq('pending',PulseMonitor::assess($row,9000,2000,1000)['status'],'pending not healthy');
eq('healthy',PulseMonitor::assess(['tick_at_ms'=>9000,'completed_at_ms'=>9500],10000,2000,1000)['status'],'healthy');

final class FixtureAdapter implements TenantAdapter {
    public string $mode='good'; public array $config=[];
    public function activate(string $tenant): void {
        if ($tenant === 'B' && $this->mode === 'error') throw new RuntimeException('synthetic adapter failure');
        if ($tenant === 'B' && $this->mode === 'leak') return;
        $this->config=$this->mode === 'missing' && $tenant === 'B' ? [] : ['currency'=>$tenant === 'A' ? 'AAA' : 'BBB'];
    }
    public function inspect(array $keys): array { return array_intersect_key($this->config,array_flip($keys)); }
}
final class FixtureHandler extends Handler {
    public function report(Throwable $e) { fwrite(STDERR, 'WORKER_REPORT '.get_class($e).' '.$e->getMessage()."\n"); }
}
$root=sys_get_temp_dir().'/saas-preflight-test-'.bin2hex(random_bytes(6));mkdir($root);
$database=$root.'/queue.sqlite';touch($database);
$app=new Application($root);
$app->instance('env','testing');
$app->instance('config',new Repository([
    'app'=>['env'=>'testing','debug'=>false,'key'=>'base64:'.base64_encode(str_repeat('x',32))],
    'database'=>['default'=>'sqlite','connections'=>['sqlite'=>['driver'=>'sqlite','database'=>$database,'prefix'=>'','foreign_key_constraints'=>true]]],
    'queue'=>['default'=>'database','connections'=>['database'=>['driver'=>'database','connection'=>'sqlite','table'=>'jobs','queue'=>'default','retry_after'=>90,'after_commit'=>false]],'failed'=>['driver'=>'null']],
]));
$app->register(EventServiceProvider::class);$app->register(DatabaseServiceProvider::class);
$app->register(\Illuminate\Bus\BusServiceProvider::class);$app->register(QueueServiceProvider::class);
$app->singleton(ExceptionHandler::class,FixtureHandler::class);$app->instance('log',new NullLogger());
$app['events']->listen(\Illuminate\Queue\Events\JobExceptionOccurred::class, function($event) { fwrite(STDERR, 'WORKER_ERROR '.get_class($event->exception).' '.$event->exception->getMessage()."\n"); });
// Compare the projection with Laravel's actual Event::isDue for both repeated local minutes.
$mutex = new class implements \Illuminate\Console\Scheduling\EventMutex {
    public function create(\Illuminate\Console\Scheduling\Event $event) { return true; }
    public function exists(\Illuminate\Console\Scheduling\Event $event) { return false; }
    public function forget(\Illuminate\Console\Scheduling\Event $event) {}
};
$event=(new \Illuminate\Console\Scheduling\Event($mutex,'fixture','Europe/London'))->cron('30 1 * * *')->evenInMaintenanceMode();
foreach ($fall['occurrences'] as $occurrence) {
    \Illuminate\Support\Carbon::setTestNow($occurrence['utc']);
    yes($event->isDue($app),'Laravel event agrees with projected fall instant');
}
\Illuminate\Support\Carbon::setTestNow('2026-10-25T02:30:00Z');
yes(!$event->isDue($app),'Laravel event rejects unrelated minute');
\Illuminate\Support\Carbon::setTestNow();
$db=$app['db']->connection();$app->instance(ConnectionInterface::class,$db);
\Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$adapter=new FixtureAdapter();$app->instance(TenantAdapter::class,$adapter);
$db->statement('CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue VARCHAR NOT NULL, payload TEXT NOT NULL, attempts INTEGER NOT NULL, reserved_at INTEGER NULL, available_at INTEGER NOT NULL, created_at INTEGER NOT NULL)');
$migration=require __DIR__.'/../database/migrations/2026_01_01_000001_create_saas_preflight_tables.php';
$migration->up();
$queue=$app['queue']->connection('database');$worker=$app['queue.worker'];$options=new WorkerOptions(sleep:0);
foreach (['good','leak','missing','error'] as $mode) {
    $adapter->mode=$mode;
    $queue->push(new TenantAuditJob($mode.'-a','A',['currency'=>'AAA']));
    $queue->push(new TenantAuditJob($mode.'-b','B',['currency'=>'BBB']));
    $worker->runNextJob('database','default',$options);$worker->runNextJob('database','default',$options);
    $a=(array)$db->table('saas_preflight_tenant_results')->where('probe_id',$mode.'-a')->first();
    $b=(array)$db->table('saas_preflight_tenant_results')->where('probe_id',$mode.'-b')->first();
    eq('ok',$a['status'],$mode.' A');eq($mode === 'good' ? 'ok' : ($mode === 'error' ? 'adapter_error' : 'mismatch'),$b['status'],$mode.' B');
    eq($a['worker_pid'],$b['worker_pid'],$mode.' same process');
    eq($mode === 'good' ? 'ok' : ($mode === 'error' ? 'adapter_error' : 'mismatch'),(new TenantAudit($db))->compare($mode.'-a',$mode.'-b')['status'],$mode.' pair');
    eq('different_worker_or_order',(new TenantAudit($db))->compare($mode.'-b',$mode.'-a')['status'],$mode.' reverse');
    yes(!str_contains(json_encode($b),'BBB') && !str_contains(json_encode($b),'AAA'),'result excludes values');
}
eq('incomplete',(new TenantAudit($db))->compare('good-a','does-not-exist')['status'],'missing result');
$monitor=new PulseMonitor($db,$queue);
$queue->later(3600,new PulseJob('unrelated','delayed'));
yes($monitor->tick('primary'),'first pulse enqueued');yes(!$monitor->tick('primary'),'pending pulse not duplicated');
eq('pending',$monitor->status('primary',60000,60000)['status'],'queued pulse pending');
$old=$monitor->status('primary',60000,60000)['pending_id'];
yes(!$monitor->resetPending('primary',str_repeat('a',32)),'wrong recovery ID rejected');
yes($monitor->resetPending('primary',$old),'exact pending recovery');
yes($monitor->tick('primary'),'new probe after explicit recovery');
$new=$monitor->status('primary',60000,60000)['pending_id'];
$worker->runNextJob('database','default',$options);
eq($new,$monitor->status('primary',60000,60000)['pending_id'],'late old pulse cannot acknowledge new probe');
$worker->runNextJob('database','default',$options);
eq('healthy',$monitor->status('primary',60000,60000)['status'],'worker completion');
eq(1,$db->table('jobs')->count(),'unrelated intentionally delayed job remains');
// Exercise the registered Artisan commands and the same real queue/worker.
(new \TosunDebug\SaasPreflight\ServiceProvider($app))->boot();
$artisan = new \Illuminate\Console\Application($app,$app['events'],'fixture');
$app->instance('artisan',$artisan);
eq(0,$artisan->call('saas:pulse-tick',['channel'=>'artisan','--connection'=>'database','--queue'=>'default']),'artisan tick');
eq(1,$artisan->call('saas:pulse-status',['channel'=>'artisan']),'artisan pending');
$worker->runNextJob('database','default',$options);
eq(0,$artisan->call('saas:pulse-status',['channel'=>'artisan']),'artisan healthy');
// Observation and recovery require the database, not a configured queue driver.
$app['config']->set('queue.default','unconfigured');
eq(0,$artisan->call('saas:pulse-status',['channel'=>'artisan']),'status works with unavailable queue driver');
try { (new PulseMonitor($db))->tick('no-queue'); throw new RuntimeException('tick accepted without queue'); }
catch (LogicException $e) { eq('QUEUE_REQUIRED',$e->getMessage(),'tick requires queue'); }
eq(0,$db->table('saas_preflight_pulses')->where('channel','no-queue')->count(),'no tick recorded without queue');
yes($monitor->tick('recover'),'enqueue recovery fixture');
$recoveryId=$monitor->status('recover',60000,60000)['pending_id'];
eq(0,$artisan->call('saas:pulse-reset',['channel'=>'recover','pending-id'=>$recoveryId]),'reset works with unavailable queue driver');
$app['config']->set('queue.default','database');
echo json_encode(['status'=>'PASS','php'=>PHP_VERSION,'worker_pid'=>getmypid(),'real_database_queue'=>true,'scenarios'=>['tenant_good','tenant_leak','tenant_missing','pulse','dst','cross_product']],JSON_THROW_ON_ERROR)."\n";
