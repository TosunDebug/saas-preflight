<?php
declare(strict_types=1);
namespace TosunDebug\SaasPreflight;

final class ServiceProvider extends \Illuminate\Support\ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        if ($this->app->runningInConsole()) $this->commands([PulseTickCommand::class, PulseStatusCommand::class, PulseResetCommand::class]);
    }
}
