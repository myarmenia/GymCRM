<?php

namespace App\Providers;

use App\Services\Access\GymPermissionContext;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use WeakMap;

class PermissionContextServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(GymPermissionContext::class);
    }

    public function boot(): void
    {
        $jobs = new WeakMap;
        $commands = new WeakMap;
        $context = fn () => $this->app->make(GymPermissionContext::class);
        Event::listen(JobProcessing::class, function (JobProcessing $event) use ($jobs, $context): void {
            $jobs[$event->job] = $context()->beginBoundary();
        });
        // Both Worker and SyncQueue emit JobAttempted in finally, including failure.
        Event::listen(JobAttempted::class, function (JobAttempted $event) use ($jobs, $context): void {
            if (isset($jobs[$event->job])) {
                $context()->finish($jobs[$event->job]);
                unset($jobs[$event->job]);
            }
        });
        Event::listen(CommandStarting::class, function (CommandStarting $event) use ($commands, $context): void {
            $commands[$event->input] = $context()->beginBoundary();
        });
        Event::listen(CommandFinished::class, function (CommandFinished $event) use ($commands, $context): void {
            if (isset($commands[$event->input])) {
                $context()->finish($commands[$event->input]);
                unset($commands[$event->input]);
            }
        });
        Event::listen([Looping::class, WorkerStopping::class], fn () => $context()->reset());
        $this->app->terminating(fn () => $context()->reset());
    }
}
