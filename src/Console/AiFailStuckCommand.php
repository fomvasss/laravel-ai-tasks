<?php

declare(strict_types=1);

namespace Fomvasss\AiTasks\Console;

use Fomvasss\AiTasks\Core\AI;
use Fomvasss\AiTasks\Events\AiRunFailed;
use Fomvasss\AiTasks\Models\AiRun;
use Fomvasss\AiTasks\Support\ExecutionContext;
use Fomvasss\AiTasks\Support\RunRetrier;
use Illuminate\Console\Command;

class AiFailStuckCommand extends Command
{
    protected $signature = 'ai:fail-stuck
        {--minutes= : No progress for this long (default: dashboard.stuck_after_minutes)}
        {--limit=100 : Max runs per call}
        {--dry-run : Only list runs that would be closed}';

    protected $description = 'Close stuck queued/running ai_runs as dead and call the task\'s onFailed()';

    public function handle(): int
    {
        $minutes = $this->option('minutes') !== null
            ? (int) $this->option('minutes')
            : (int) config('ai-tasks.dashboard.stuck_after_minutes', 15);

        $runs = AiRun::query()->stuck($minutes)->limit((int) $this->option('limit'))->get();

        if ($runs->isEmpty()) {
            $this->info('No stuck runs found.');
            return self::SUCCESS;
        }

        $error = "stuck: no progress for {$minutes} min, the process was likely killed (request timeout, out of memory, restart)";
        $rows = [];

        foreach ($runs as $run) {
            if ($this->option('dry-run')) {
                $rows[] = [$run->id, $run->task, $run->status, 'would close'];
                continue;
            }

            // Conditional, so a worker that finished the run meanwhile keeps its result
            $closed = AiRun::query()->whereKey($run->id)->whereIn('status', ['queued', 'running'])->update([
                'status' => 'dead',
                'error' => $error,
                'finished_at' => now(),
            ]);

            if (! $closed) {
                $rows[] = [$run->id, $run->task, $run->status, 'skipped: finished meanwhile'];
                continue;
            }

            $run->refresh();
            event(new AiRunFailed($run));

            // Nothing called onFailed() for it: the process that would have is gone
            $task = RunRetrier::reconstruct($run);
            if ($task) {
                ExecutionContext::run($task::class, $run->executionContext(), fn () => AI::failFinally($task, $error, $run));
            }

            $rows[] = [$run->id, $run->task, 'dead', $task ? 'closed, onFailed() called' : 'closed (task not reconstructable, onFailed() not called)'];
        }

        $this->table(['ID', 'Task', 'Status', 'Result'], $rows);

        return self::SUCCESS;
    }
}
