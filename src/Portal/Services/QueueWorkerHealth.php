<?php

namespace MM\Aeris\Portal\Services;

use Carbon\CarbonImmutable;
use ErrorException;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class QueueWorkerHealth
{
    private ?string $workerId = null;

    /** @var array<string, string> */
    private array $subscriptions = [];

    private int $timeout = 60;

    private int $lastLoop = 0;

    /**
     * Record idle consumers, including every queue they are configured to poll.
     *
     * @param  Looping  $event  Queue consumer iteration.
     * @return void
     */
    public function looping(Looping $event): void
    {
        $connection = $event->connectionName ?? config('queue.default');
        $queues = $event->queue ?? config('queue.connections.'.$connection.'.queue') ?? 'default';
        $this->subscriptions[$connection] = $queues;
        $this->timeout = $event->workerOptions?->timeout ?? 60;
        if (time() - $this->lastLoop >= 5) {
            $this->record($connection, $queues);
            $this->lastLoop = time();
        }
    }

    /**
     * Preserve a long job's expected execution window instead of calling it dead.
     *
     * @param  string  $connection  Queue connection name.
     * @param  Job  $job  Job being started.
     * @return void
     */
    public function processing(string $connection, Job $job): void
    {
        if (! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true)) {
            return;
        }
        $this->record($connection, $this->subscriptions[$connection] ?? $job->getQueue() ?? 'default',
            max(60, $job->timeout() ?? $this->timeout));
    }

    /**
     * Record a completed or failed job without altering its outcome.
     *
     * @param  string  $connection  Queue connection name.
     * @param  Job  $job  Job that has left execution.
     * @return void
     */
    public function finished(string $connection, Job $job): void
    {
        if (! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true)) {
            return;
        }
        $this->record($connection, $this->subscriptions[$connection] ?? $job->getQueue() ?? 'default');
    }

    /**
     * Return this consumer's identity once it has recorded a heartbeat.
     *
     * @return string|null Consumer UUID, or null outside a database or Redis queue consumer.
     */
    public function workerId(): ?string
    {
        return $this->workerId;
    }

    /**
     * Report whether a consumer can no longer be running code it started earlier.
     *
     * A graceful stop, a confirmed dead or replaced local process, or a later idle loop each prove the
     * consumer has left any job it was running at $since.
     *
     * @param  string  $workerId  Consumer UUID.
     * @param  CarbonImmutable  $since  When the work in question started.
     * @return bool Whether the consumer has provably moved on.
     */
    public function movedOn(string $workerId, CarbonImmutable $since): bool
    {
        $rows = DB::table('queue_worker_heartbeats')->where('worker_id', $workerId)->get();
        foreach ($rows as $row) {
            if ($row->stopped_at !== null || $this->locallyDead($row->host_signature, (int) $row->pid, $row->process_token)) {
                return true;
            }
            if ($row->busy_until === null && CarbonImmutable::parse($row->last_seen_at)->greaterThan($since)) {
                return true;
            }
        }

        return false;
    }

    /**
     * List current consumers for operator display.
     *
     * @return Collection<int, object{worker_id: string, queues: string, pid: int, last_seen_at: string, busy: bool, stopped: bool}> Consumers seen in the last day.
     */
    public function consumers(): Collection
    {
        return DB::table('queue_worker_heartbeats')->orderByDesc('last_seen_at')->get()->groupBy('worker_id')
            ->map(fn (Collection $rows, string $id) => (object) [
                'worker_id' => $id,
                'queues' => $rows->pluck('queue')->unique()->implode(', '),
                'pid' => (int) $rows->first()->pid,
                'last_seen_at' => $rows->max('last_seen_at'),
                'busy' => $rows->contains(fn ($row) => $row->busy_until !== null && CarbonImmutable::parse($row->busy_until)->isFuture()),
                'stopped' => $rows->contains(fn ($row) => $row->stopped_at !== null)
                    || $this->locallyDead($rows->first()->host_signature, (int) $rows->first()->pid, $rows->first()->process_token),
            ])->values();
    }

    /**
     * Mark graceful shutdown immediately, rather than waiting for heartbeat expiry.
     *
     * @return void
     */
    public function stopped(): void
    {
        if ($this->workerId === null) {
            return;
        }
        try {
            DB::table('queue_worker_heartbeats')->where('worker_id', $this->workerId)->update(['stopped_at' => now()]);
        } catch (QueryException $exception) {
            report($exception);
        }
    }

    /**
     * Check the portal's default background queue using independent consumer records.
     *
     * @return array{state: string, connection: string, queue: string} Public queue health.
     */
    public function status(): array
    {
        $connection = config('queue.default');
        $queue = config('queue.connections.'.$connection.'.queue') ?? 'default';
        $result = ['state' => 'unknown', 'connection' => $connection, 'queue' => $queue];
        if (! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true)) {
            return array_replace($result, ['state' => 'unsupported']);
        }
        try {
            $rows = DB::table('queue_worker_heartbeats')->where('connection', $connection)->where('queue', $queue)
                ->orderByDesc('last_seen_at')->limit(200)->get();
        } catch (QueryException $exception) {
            report($exception);

            return array_replace($result, ['state' => 'error']);
        }
        $busy = false;
        foreach ($rows as $row) {
            if ($row->stopped_at !== null || $this->locallyDead($row->host_signature, $row->pid, $row->process_token)) {
                continue;
            }
            $jobRunning = $row->busy_until !== null && CarbonImmutable::parse($row->busy_until)->isFuture();
            if (CarbonImmutable::parse($row->last_seen_at)->greaterThanOrEqualTo(now()->subSeconds(60))) {
                return array_replace($result, ['state' => $jobRunning ? 'busy' : 'healthy']);
            }
            $busy = $busy || $jobRunning;
        }

        return array_replace($result, ['state' => $busy ? 'busy' : ($rows->isEmpty() || $rows->count() === 200 ? 'unknown' : 'unavailable')]);
    }

    /**
     * Persist telemetry without allowing an observability failure to fail a site job.
     *
     * @param  string  $connection  Queue connection name.
     * @param  string  $queues  Comma-separated subscribed queues.
     * @param  int|null  $busySeconds  Expected maximum execution time, or idle.
     * @return void
     */
    private function record(string $connection, string $queues, ?int $busySeconds = null): void
    {
        if (! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true)) {
            return;
        }
        $this->workerId ??= (string) Str::uuid();
        $pid = getmypid();
        $rows = [];
        foreach (array_unique(array_filter(array_map('trim', explode(',', $queues)))) as $queue) {
            $rows[] = ['worker_id' => $this->workerId, 'connection' => $connection, 'queue' => $queue,
                'host_signature' => $this->hostSignature(), 'pid' => $pid, 'process_token' => $this->processToken($pid),
                'last_seen_at' => now(), 'busy_until' => $busySeconds === null ? null : now()->addSeconds($busySeconds + 30),
                'stopped_at' => null];
        }
        try {
            DB::table('queue_worker_heartbeats')->upsert($rows, ['worker_id', 'connection', 'queue'],
                ['host_signature', 'pid', 'process_token', 'last_seen_at', 'busy_until', 'stopped_at']);
            DB::table('queue_worker_heartbeats')->where('last_seen_at', '<', now()->subDay())
                ->where(fn ($query) => $query->whereNull('busy_until')->orWhere('busy_until', '<', now()))->delete();
        } catch (QueryException $exception) {
            report($exception);
        }
    }

    /**
     * Detect a dead same-host consumer even when it died during a long job.
     *
     * @param  string  $host  Recorded host and process-namespace signature.
     * @param  int  $pid  Consumer process identifier.
     * @param  string|null  $token  Linux process start token, protecting against PID reuse.
     * @return bool Whether local inspection positively identifies a dead or replaced process.
     */
    private function locallyDead(string $host, int $pid, ?string $token): bool
    {
        if ($host !== $this->hostSignature() || $pid < 1 || ! function_exists('posix_kill')) {
            return false;
        }
        if (! posix_kill($pid, 0)) {
            return posix_get_last_error() === 3;
        }
        $current = $this->processToken($pid);

        return $token !== null && $current !== null && $current !== $token;
    }

    /**
     * Identify a host without exposing its name or confusing separate Linux PID namespaces.
     *
     * @return string Internal host signature.
     */
    private function hostSignature(): string
    {
        $namespace = is_link('/proc/self/ns/pid') ? readlink('/proc/self/ns/pid') : '';

        return hash('sha256', php_uname('n').'|'.$namespace);
    }

    /**
     * Read Linux process start time without inspecting arguments or credentials.
     *
     * @param  int  $pid  Process identifier.
     * @return string|null Start token when local process metadata is available.
     */
    private function processToken(int $pid): ?string
    {
        $path = '/proc/'.$pid.'/stat';
        if (! is_readable($path)) {
            return null;
        }
        try {
            $stat = file_get_contents($path);
        } catch (ErrorException $exception) {
            if (is_file($path)) {
                report($exception);
            }

            return null;
        }
        if ($stat === false) {
            return null;
        }
        $end = strrpos($stat, ')');
        if ($end === false) {
            return null;
        }
        $fields = preg_split('/\s+/', trim(substr($stat, $end + 1)));

        return $fields[19] ?? null;
    }
}
