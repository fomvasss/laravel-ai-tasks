<?php

declare(strict_types=1);

namespace Fomvasss\AiTasks\Tests;

use Fomvasss\AiTasks\AiServiceProvider;
use Fomvasss\AiTasks\DTO\AiPayload;
use Fomvasss\AiTasks\Events\AiRunFailed;
use Fomvasss\AiTasks\Events\AiTaskFailedFinally;
use Fomvasss\AiTasks\Models\AiRun;
use Fomvasss\AiTasks\Tasks\AiTask;
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\TestCase;

class FailStuckTestTask extends AiTask
{
    public static array $failed = [];

    public function __construct(private readonly string $text = 'default') {}

    public function modality(): string
    {
        return 'text';
    }

    public function serializeForQueue(): array
    {
        return [$this->text];
    }

    public function toPayload(): AiPayload
    {
        return new AiPayload('text', [$this->text]);
    }

    public function onFailed(\Throwable|string $reason): void
    {
        self::$failed[] = [$this->text, $reason];
    }
}

class FailStuckTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [AiServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->artisan('migrate');
        FailStuckTestTask::$failed = [];
    }

    private function makeRun(string $status, int $minutesAgo, string $dispatch = 'sync', array $request = []): AiRun
    {
        $run = AiRun::create([
            'tenant_id' => 'default',
            'task' => 'fail_stuck_test',
            'driver' => 'openai',
            'modality' => 'text',
            'dispatch' => $dispatch,
            'status' => $status,
            'request' => [
                'modality' => 'text',
                'task_class' => FailStuckTestTask::class,
                'task_args' => ['summary of CW-114'],
                ...$request,
            ],
        ]);

        $run->forceFill(['created_at' => now()->subMinutes($minutesAgo), 'started_at' => $status === 'running' ? now()->subMinutes($minutesAgo) : null])->saveQuietly();

        return $run->fresh();
    }

    public function test_closes_stuck_runs_as_dead_and_calls_on_failed(): void
    {
        Event::fake([AiRunFailed::class, AiTaskFailedFinally::class]);

        $running = $this->makeRun('running', 60);
        $queued = $this->makeRun('queued', 60, 'queue');

        $this->artisan('ai:fail-stuck')->assertSuccessful();

        foreach ([$running, $queued] as $run) {
            $run = $run->fresh();
            $this->assertSame('dead', $run->status);
            $this->assertStringStartsWith('stuck: no progress for 15 min', $run->error);
            $this->assertNotNull($run->finished_at);
        }

        $this->assertCount(2, FailStuckTestTask::$failed);
        $this->assertSame('summary of CW-114', FailStuckTestTask::$failed[0][0]);
        Event::assertDispatchedTimes(AiRunFailed::class, 2);
        Event::assertDispatchedTimes(AiTaskFailedFinally::class, 2);
    }

    public function test_leaves_recent_and_finished_runs_alone(): void
    {
        $recent = $this->makeRun('running', 5);
        $finished = $this->makeRun('ok', 60);
        // a delayed run is not due yet
        $delayed = $this->makeRun('queued', 60, 'queue', ['available_at' => now()->addHour()->toDateTimeString()]);

        $this->artisan('ai:fail-stuck')->expectsOutputToContain('No stuck runs found')->assertSuccessful();

        $this->assertSame('running', $recent->fresh()->status);
        $this->assertSame('ok', $finished->fresh()->status);
        $this->assertSame('queued', $delayed->fresh()->status);
        $this->assertSame([], FailStuckTestTask::$failed);
    }

    public function test_minutes_option_and_dry_run(): void
    {
        $run = $this->makeRun('running', 5);

        $this->artisan('ai:fail-stuck', ['--minutes' => 3, '--dry-run' => true])->expectsOutputToContain('would close')->assertSuccessful();
        $this->assertSame('running', $run->fresh()->status);

        $this->artisan('ai:fail-stuck', ['--minutes' => 3])->assertSuccessful();
        $this->assertSame('dead', $run->fresh()->status);
    }

    public function test_closes_a_run_whose_task_cannot_be_rebuilt(): void
    {
        $run = $this->makeRun('running', 60, 'sync', ['task_class' => 'App\\Missing\\Task']);

        $this->artisan('ai:fail-stuck')->expectsOutputToContain('onFailed() not called')->assertSuccessful();

        $this->assertSame('dead', $run->fresh()->status);
        $this->assertSame([], FailStuckTestTask::$failed);
    }

    public function test_dead_stuck_run_can_still_be_retried(): void
    {
        $run = $this->makeRun('running', 60);

        $this->artisan('ai:fail-stuck')->assertSuccessful();

        $this->assertTrue($run->fresh()->canRetry());
    }
}
