# Artisan commands

| Command | Description |
|---|---|
| [`ai:make-task`](#aimake-task) | Generate a task class |
| [`ai:request`](#airequest) | Ad-hoc sync or queued request |
| [`ai:runs`](#airuns) | List recent `ai_runs` |
| [`ai:retry`](#airetry) | Re-dispatch failed and stuck runs |
| [`ai:prune`](#aiprune) | Apply the retention settings to `ai_runs` |
| [`ai:fail-stuck`](#aifail-stuck) | Close stuck runs as `dead` |
| [`ai:budget`](#aibudget) | Tenant's spend vs limit |
| [`ai:models`](#aimodels) | Models available from a provider's API |

## ai:make-task

```bash
php artisan ai:make-task SummarizeTask
php artisan ai:make-task Orders/AnalyzeTask --queued
```

Creates the class in `App\Ai\Tasks` (subdirectories via `/`), with `SerializesModelsAi`.

| Option | Description |
|---|---|
| `--queued` | Implement `ShouldQueueAi` |
| `--force` | Overwrite an existing file |

## ai:request

```bash
php artisan ai:request "Summarize the plot of Hamlet"
php artisan ai:request "..." --driver=anthropic --raw
php artisan ai:request "..." --queue
```

| Option | Description |
|---|---|
| `--driver=` | Driver name |
| `--modality=text` | `text` or `embed` |
| `--temperature=` | Sent only when given (some models reject it) |
| `--tenant=` | Tenant ID |
| `--queue` | Dispatch to the queue, print the run id |
| `--json` | Print the content only |
| `--raw` | Also print usage: tokens, cost |

## ai:runs

```bash
php artisan ai:runs --task=summarize --status=dead --limit=50
```

| Option | Description |
|---|---|
| `--tenant=` | Filter by tenant |
| `--task=` | Filter by task name |
| `--status=` | Filter by status |
| `--limit=20` | Rows |

## ai:retry

Re-dispatches runs with status `error` or `dead`: rebuilds the task from `task_class`/`task_args` in `ai_runs.request` and re-queues it into the same row (status goes back to `queued`).

```bash
php artisan ai:retry                      # failures from the last 24h
php artisan ai:retry --since=1h --limit=10
php artisan ai:retry --stuck              # also stuck queued/running runs
php artisan ai:retry --dry-run            # list only, change nothing
```

| Option | Description |
|---|---|
| `--since=24h` | Period in hours |
| `--limit=50` | Max runs |
| `--stuck` | Include [stuck](../usage/dashboard.md#stuck-runs) runs |
| `--dry-run` | Only list what would be retried |

Task constructor arguments are stored only with `AI_STORE_REQUEST=true` — runs recorded without them are listed as skipped. Tasks whose constructor has no required parameters can always be retried.

A failed attempt of a sync call whose fallback driver then answered is not retried — the call already has its result (`response.superseded_by` points to the row that answered).

A run whose payload `ai:prune` stripped is listed as skipped: its constructor arguments are gone.

## ai:prune

Applies [`retention`](../configuration.md#retention): deletes runs older than `days`, then strips the prompt and output from runs older than `payload_days`. Runs still `queued`, `running`, `waiting` or `paused` are left alone whatever their age. Does nothing while both settings are `null`.

```bash
php artisan ai:prune
php artisan ai:prune --dry-run    # count only, change nothing
```

| Option | Description |
|---|---|
| `--chunk=500` | Rows per batch |
| `--dry-run` | Only count rows to delete and payloads to strip |

The package doesn't schedule it — add it to your scheduler:

```php
// routes/console.php
Schedule::command('ai:prune')->dailyAt('03:55')->withoutOverlapping();
```

Rows are deleted with `MassPrunable`, so `php artisan model:prune --model="Fomvasss\AiTasks\Models\AiRun"` deletes them as well (without stripping payloads).

## ai:fail-stuck

Closes [stuck](../usage/dashboard.md#stuck-runs) runs: `queued`/`running` without progress for longer than `dashboard.stuck_after_minutes`. Such a run is what a killed process leaves behind — a web request cut off by its time limit (PHP-FPM `request_terminate_timeout`, Octane `max_execution_time`), a worker out of memory, a restart during a deploy, a lost queue payload. Nothing else ever finishes it.

Each run gets status `dead`, an `error` starting with `stuck:` and `finished_at`. `AiRunFailed` fires, and the task is rebuilt from `ai_runs.request` to call its `onFailed()` with `AiTaskFailedFinally` — the process that would have called them is gone, so the app can clear its own state (a "generating…" flag, a lock). A task that can't be rebuilt (no `task_args`, payload pruned, class gone) is still closed, without `onFailed()`.

```bash
php artisan ai:fail-stuck
php artisan ai:fail-stuck --minutes=30
php artisan ai:fail-stuck --dry-run    # list only, change nothing
```

| Option | Description |
|---|---|
| `--minutes=` | No progress for this long; default `dashboard.stuck_after_minutes` |
| `--limit=100` | Max runs per call |
| `--dry-run` | Only list what would be closed |

The package doesn't schedule it — add it to your scheduler:

```php
// routes/console.php
Schedule::command('ai:fail-stuck')->everyFiveMinutes()->withoutOverlapping();
```

The threshold must be above your slowest task's runtime: a run still in progress past it is closed, and when it finishes anyway it overwrites `dead` with its result — and both `onFailed()` and `onCompleted()` are called.

A closed run stays retryable: `ai:retry` and the dashboard pick up `dead` runs. Prefer closing for a sync call — whoever waited for it is long gone — and `ai:retry --stuck` for a queued task whose result is still needed.

## ai:budget

```bash
php artisan ai:budget tenant-abc
php artisan ai:budget tenant-abc --month=2026-09
php artisan ai:budget tenant-abc --from=2026-09-01 --to=2026-09-15
```

| Argument / option | Description |
|---|---|
| `tenant` | Tenant ID, default `default` |
| `--month=` | Month `YYYY-MM` |
| `--from=`, `--to=` | Date range `YYYY-MM-DD`; `--to` defaults to today |

## ai:models

```bash
php artisan ai:models                       # all configured drivers
php artisan ai:models gemini                # one driver
php artisan ai:models openai --filter=gpt-5 # filter by substring
php artisan ai:models anthropic --detail    # token limits, release date, capabilities
```

The currently configured model is marked with `✓`. Groq, Mistral, DeepSeek, xAI, Ollama and OpenRouter are queried via the OpenAI-compatible `/v1/models` endpoint at each provider's default URL; set `ai.providers.{driver}.url` only to override it (e.g. a self-hosted Ollama).

From code — [`AI::models()`](facade.md#listing-models).
