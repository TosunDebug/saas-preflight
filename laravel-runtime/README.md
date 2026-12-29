# SaaS Preflight · Laravel runtime

Version 0.1.0-alpha.1. Three explicit diagnostics for Laravel 12/13 and PHP 8.3+. This is an alpha source candidate. Registry publication and platform support must be checked separately.

- **Tenant pair** submits caller-declared A/B jobs to a real Laravel queue, compares adapter results, and reports mismatch, incomplete, adapter failure, or different worker/order. It does not discover tenants or automatically configure tenancy.
- **Queue pulse** tracks the scheduler's latest tick separately from a pending probe and the worker's completion. One probe per channel can be pending. It cannot prove every worker or another queue is healthy.
- **Schedule preview** compares exact intended local time pairs with a cron projection, using UTC minutes to show extras, missing local times and repeated local times. It does not execute Laravel commands or evaluate environment conditions, mutexes or runtime filters.

## Setup

In this source package, run `composer install --no-scripts --no-plugins`, then `composer test`. Tests use a synthetic SQLite database and require pdo_sqlite. The application's database must support the migration and queue driver selected by the caller. Package discovery registers the service provider in Laravel. Run `php artisan migrate` explicitly after reviewing the two tables. The migration's rollback drops them and their diagnostic records.

### Preview a schedule

```sh
php bin/saas-preflight schedule examples/schedule.json
```

From an installed dependency use `vendor/bin/saas-preflight schedule path/to/input.json`. Input accepts a cron expression, an IANA timezone, inclusive local `from`/`to` dates and an array of distinct `HH:mm` pairs. Maximum span is 371 local dates. Output includes UTC instants and offsets. Dense schedules with over 20,000 extras are rejected. The result is a cron projection, not proof a scheduler or job ran.

### Observe a queue pulse

After installing and migrating, configure a real Laravel queue and its worker. Schedule this command every minute in the application's own schedule:

```php
use Illuminate\Support\Facades\Schedule;
Schedule::command('saas:pulse-tick primary --connection=database --queue=default')->everyMinute();
```

```sh
php artisan saas:pulse-status primary --scheduler-max-ms=120000 --worker-max-ms=120000
```

Status is `healthy`, `pending`, `scheduler_stale`, `worker_stale`, `dispatch_error`, `clock_unknown` or `unknown`. Status and reset read or update only the diagnostic database and do not resolve a queue driver. A fresh tick without worker completion is not healthy. If scheduler and worker both stop, scheduler_stale is reported first. Check the same channel and choose thresholds longer than your normal scheduling and processing delay.

If a job is permanently lost, inspect its exact `pending_id` from status and explicitly clear it using `php artisan saas:pulse-reset primary OBSERVED_ID`. The comparison prevents an older job from acknowledging a newer pulse. Reset removes prior completion evidence and does not remove a queued job. Repeated manual resets can create extra queued jobs. Never automate reset without your own recovery policy. The scheduler and worker need access to the same diagnostic database. The default Artisan commands use the default database.

`php bin/saas-preflight pulse-assess examples/pulse.json` evaluates supplied observations offline. It does not access a queue.

### Verify a tenant pair

Implement `TenantAdapter` in the application and bind it to the container. Its `activate` method must use the application's real tenant bootstrapping path, and `inspect` must read only requested keys from actual runtime configuration. Queue A and B in order on an isolated test queue and run one worker:

```php
use Illuminate\Support\Facades\Queue;
use TosunDebug\SaasPreflight\TenantAudit;
use TosunDebug\SaasPreflight\TenantAuditJob;

Queue::connection('database')->push(new TenantAuditJob('probe-a', 'A', ['currency' => 'AAA']), '', 'tenant-check');
Queue::connection('database')->push(new TenantAuditJob('probe-b', 'B', ['currency' => 'BBB']), '', 'tenant-check');
// After the worker has processed both jobs:
$result = app(TenantAudit::class)->compare('probe-a', 'probe-b');
```

The caller provides unique probe IDs. `ok` requires both strict comparisons, distinct tenants, the same worker process identity and monotonic A-before-B completion. A missing result is `incomplete`, different processes or reversed order give `different_worker_or_order`. Other workers on the queue can make a run inconclusive. Adapter errors are `adapter_error`. This observes only the keys and adapter provided; it cannot prove arbitrary tenant isolation.

**Privacy:** expected values are serialized into the Laravel queue payload. Supply synthetic or non-secret values only. Results store tenant IDs, mismatch key names, process identity and times, but not compared values or exception messages. Choose storage permissions, retention and deletion suitable for your application. No network calls are made by these diagnostics themselves. A queue driver may communicate with its configured backend.

## Verification

`composer test` runs real Laravel database queue jobs through one worker process with synthetic SQLite records, tests both leakage and missing configuration, pulse deduplication and explicit recovery, a delayed unrelated job, DST gap/repeat and cross-product times. It compares repeated instants to Laravel's `Event::isDue`. Other queue drivers, database engines, platforms and framework versions require their own verification.

[Türkçe](README.tr.md)
