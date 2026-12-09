<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Services\Access\GymPermissionContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Mockery;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PermissionContextLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Gym $first;
    private Gym $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->first = Gym::query()->create(['name' => 'First']);
        $this->second = Gym::query()->create(['name' => 'Second']);
        config()->set('permission.teams', true);
        app(PermissionRegistrar::class)->teams = true;
        $this->context()->reset();
        PermissionContextProbeJob::$observed = [];
        // Laravel disables the production Symfony command-event bridge in unit
        // tests. Rebuild only this fixture's Artisan instance with that bridge.
        $kernel = app(Kernel::class);
        $kernel->rerouteSymfonyCommandEvents();
        $kernel->setArtisan(null);
    }

    public function test_real_sync_queue_starts_clean_and_selects_job_gym_uuid(): void
    {
        setPermissionsTeamId(999);
        PermissionContextProbeJob::dispatchSync($this->first->uuid);
        $this->assertSame([['entry', null], ['gym', $this->first->id]], PermissionContextProbeJob::$observed);
        $this->assertNull(getPermissionsTeamId());
        PermissionContextProbeJob::dispatchSync($this->second->uuid);
        $this->assertSame(['gym', $this->second->id], PermissionContextProbeJob::$observed[3]);
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_nested_job_does_not_inherit_parent_but_restores_it_on_success(): void
    {
        $this->context()->gym($this->first, function (): void {
            PermissionContextProbeJob::dispatchSync($this->second->uuid);
            $this->assertSame($this->first->id, getPermissionsTeamId());
        });
        $this->assertNull(PermissionContextProbeJob::$observed[0][1]);
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_job_exception_and_failure_cleanup_do_not_destroy_parent_or_next_job_context(): void
    {
        $this->context()->gym($this->first, function (): void {
            try {
                PermissionContextProbeJob::dispatchSync(null, true);
                $this->fail('Expected failed nested job.');
            } catch (RuntimeException $error) {
                $this->assertSame('Permission job failure', $error->getMessage());
            }
            $this->assertSame($this->first->id, getPermissionsTeamId());
        });
        $this->assertNull(getPermissionsTeamId());
        PermissionContextProbeJob::dispatchSync($this->second->uuid);
        $this->assertSame(['entry', null], PermissionContextProbeJob::$observed[1]);
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_real_database_worker_attempts_clear_context_after_failure_and_before_next_job(): void
    {
        $queue = app('queue')->connection('database');
        $queue->push(new PermissionContextProbeJob(null, true));
        $worker = app('queue.worker');
        try {
            $worker->process('database', $queue->pop(), new WorkerOptions(maxTries: 1));
            $this->fail('Expected failed worker attempt.');
        } catch (RuntimeException $error) {
            $this->assertSame('Permission job failure', $error->getMessage());
        }
        $this->assertNull(getPermissionsTeamId());
        $queue->push(new PermissionContextProbeJob($this->second->uuid));
        $worker->process('database', $queue->pop(), new WorkerOptions(maxTries: 1));
        $this->assertSame([['entry', null], ['entry', null], ['gym', $this->second->id]], PermissionContextProbeJob::$observed);
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_loop_and_stopping_reset_abandoned_frames_and_late_attempt_event_cannot_restore_them(): void
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('payload')->andReturn([]);
        Event::dispatch(new JobProcessing('database', $job));
        setPermissionsTeamId(999);
        Event::dispatch(new Looping('database', 'default'));
        $this->assertNull(getPermissionsTeamId());
        Event::dispatch(new JobAttempted('database', $job, true));
        $this->assertNull(getPermissionsTeamId());
        setPermissionsTeamId(999);
        Event::dispatch(new WorkerStopping);
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_repeated_attempt_event_does_not_pop_a_restored_parent_scope(): void
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('payload')->andReturn([]);
        $this->context()->gym($this->first, function () use ($job): void {
            Event::dispatch(new JobProcessing('sync', $job));
            $this->assertNull(getPermissionsTeamId());
            Event::dispatch(new JobAttempted('sync', $job, false));
            $this->assertSame($this->first->id, getPermissionsTeamId());
            Event::dispatch(new JobAttempted('sync', $job, false));
            $this->assertSame($this->first->id, getPermissionsTeamId());
        });
    }

    public function test_real_artisan_commands_start_clean_and_restore_managed_parent(): void
    {
        $observed = [];
        $uuid = $this->second->uuid;
        Artisan::command('test:permission-context', function () use (&$observed, $uuid): int {
            $observed[] = getPermissionsTeamId();
            app(GymPermissionContext::class)->gymUuid($uuid, function () use (&$observed): void {
                $observed[] = getPermissionsTeamId();
            });
            setPermissionsTeamId(999);
            return 0;
        });
        setPermissionsTeamId(777);
        $this->assertSame(0, Artisan::call('test:permission-context'));
        $this->assertSame([null, $this->second->id], $observed);
        $this->assertNull(getPermissionsTeamId());
        $this->context()->gym($this->first, function (): void {
            Artisan::call('test:permission-context');
            $this->assertSame($this->first->id, getPermissionsTeamId());
        });
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_real_artisan_exception_restores_parent_and_does_not_leak_to_the_next_command(): void
    {
        $observed = [];
        Artisan::command('test:permission-context-fail', function (): void {
            setPermissionsTeamId(999);
            throw new RuntimeException('Permission command failure');
        });
        Artisan::command('test:permission-context-next', function () use (&$observed): int {
            $observed[] = getPermissionsTeamId();
            return 0;
        });
        $this->context()->gym($this->first, function (): void {
            try {
                Artisan::call('test:permission-context-fail');
                $this->fail('Expected command exception.');
            } catch (RuntimeException $error) {
                $this->assertSame('Permission command failure', $error->getMessage());
            }
            $this->assertSame($this->first->id, getPermissionsTeamId());
        });
        Artisan::call('test:permission-context-next');
        $this->assertSame([null], $observed);
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_request_or_job_boundary_does_not_restore_dirty_unmanaged_context(): void
    {
        setPermissionsTeamId(777);
        $this->context()->isolated(function (): void {
            $this->assertNull(getPermissionsTeamId());
            setPermissionsTeamId(999);
        });
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_abandoned_nested_frames_are_unwound_with_their_parent(): void
    {
        $this->context()->gym($this->first, function (): void {
            $this->context()->beginBoundary();
            setPermissionsTeamId(999);
        });
        $this->assertNull(getPermissionsTeamId());
    }

    private function context(): GymPermissionContext
    {
        return app(GymPermissionContext::class);
    }
}

class PermissionContextProbeJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public static array $observed = [];

    public function __construct(public ?string $gymUuid = null, public bool $fail = false) {}

    public function handle(GymPermissionContext $context): void
    {
        self::$observed[] = ['entry', getPermissionsTeamId()];
        if ($this->gymUuid !== null) {
            $context->gymUuid($this->gymUuid, function (): void { self::$observed[] = ['gym', getPermissionsTeamId()]; });
        }
        if ($this->fail) {
            setPermissionsTeamId(999);
            throw new RuntimeException('Permission job failure');
        }
    }
}
