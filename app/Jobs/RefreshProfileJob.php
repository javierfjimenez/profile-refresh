<?php

namespace App\Jobs;

use App\Models\Refresh;
use App\Profiles\ParsedProfile;
use App\Profiles\ParseFailure;
use App\Profiles\ProfileParser;
use App\Profiles\ProfileWriter;
use App\Profiles\RefreshScheduler;
use App\Profiles\SourceRegistry;
use App\Profiles\WriteOutcome;
use App\Refresh\AccountGate;
use App\Refresh\Admission;
use App\Refresh\Backoff;
use App\Refresh\FailurePolicy;
use App\Refresh\RefreshLog;
use App\Support\Failpoint;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Timing (TimeoutOrderTest): HTTP 10 s < job 20 s < worker 30 s < retry_after 60 s;
 * overlap lock 45 s and funnel 25 s sit between job and retry_after.
 *
 * Retry bounds: retryUntil() = refresh expires_at ($tries ignored), upstream
 * call counters (FailurePolicy), MAX_CRASHED_DELIVERIES for worker crashes.
 */
class RefreshProfileJob implements ShouldQueue
{
    use Queueable;

    public const TIMEOUT_SECONDS = 20;

    public const OVERLAP_LOCK_SECONDS = 45;

    public const MAX_CRASHED_DELIVERIES = 3;

    public int $timeout = self::TIMEOUT_SECONDS;

    public int $maxExceptions = 3;

    public function __construct(
        public readonly string $refreshId,
        public readonly int $expiresAt,
    ) {}

    public static function for(Refresh $refresh): self
    {
        return new self($refresh->id, $refresh->expires_at->getTimestamp());
    }

    public function retryUntil(): DateTimeInterface
    {
        return CarbonImmutable::createFromTimestamp($this->expiresAt);
    }

    public function middleware(): array
    {
        // Reduces double work only; correctness comes from the conditional UPDATE.
        return [(new WithoutOverlapping($this->refreshId))
            ->expireAfter(self::OVERLAP_LOCK_SECONDS)
            ->releaseAfter(5)];
    }

    public function handle(
        AccountGate $gate,
        SourceRegistry $sources,
        ProfileParser $parser,
        ProfileWriter $writer,
        FailurePolicy $policy,
        RefreshScheduler $scheduler,
    ): void {
        $refresh = Refresh::with('profile')->find($this->refreshId);
        $log = $this->logContext($refresh);

        if ($refresh === null || $refresh->status !== Refresh::PENDING) {
            RefreshLog::event('refresh.skipped', $log + ['reason' => $refresh ? "already {$refresh->status}" : 'missing']);

            return;
        }

        if ($this->crashedTooOften()) {
            $scheduler->failRefresh($refresh, 'worker_crashed', permanent: false);
            RefreshLog::event('refresh.failed', $log + ['reason' => 'worker_crashed'], 'error');

            return;
        }

        try {
            $admission = $gate->admit($refresh->account_id);

            if (! $admission->mayCallUpstream()) {
                $this->wait($admission, $log);

                return;
            }

            $gate->withinLimit(
                $refresh->account_id,
                fn () => $this->attempt($refresh, $admission, $gate, $sources, $parser, $writer, $policy, $scheduler, $log),
                fn () => $this->releaseWithLog(Backoff::seconds(1, 2, 2), 'account_concurrency_full', $log),
            );
        } finally {
            $this->deliveryFinished();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $refresh = Refresh::with('profile')->find($this->refreshId);

        if ($refresh && $refresh->status === Refresh::PENDING) {
            app(RefreshScheduler::class)->failRefresh($refresh, 'job_failed', permanent: false);
        }

        RefreshLog::event('refresh.failed', $this->logContext($refresh) + [
            'reason' => 'job_failed: '.($exception ? class_basename($exception) : 'unknown'),
        ], 'error');
    }

    private function attempt(
        Refresh $refresh,
        Admission $admission,
        AccountGate $gate,
        SourceRegistry $sources,
        ProfileParser $parser,
        ProfileWriter $writer,
        FailurePolicy $policy,
        RefreshScheduler $scheduler,
        array $log,
    ): void {
        $profile = $refresh->profile;
        $result = $sources->for($profile->source)->fetch($profile->username);
        $parsed = $parser->parse($result, $profile->source, $profile->username);

        $decision = $parsed instanceof ParseFailure
            ? $policy->decide($parsed, $refresh, $result->retryAfterSeconds, $gate->strikes($refresh->account_id))
            : null;

        $outcome = $writer->write($profile, $result, $parsed, $refresh, [
            'job_uuid' => $this->job?->uuid(),
            'delivery' => $this->attempts(),
            'retry_delay' => $decision?->retry ? $decision->delaySeconds : null,
        ]);

        // Committed, not yet acknowledged: phase 7 crash test.
        Failpoint::crashIfArmed(Failpoint::AFTER_COMMIT, $refresh->id, $log);

        $log += [
            'upstream_attempt' => $refresh->upstream_attempts + 1,
            'outcome' => $parsed instanceof ParseFailure ? $parsed->code : $outcome->value,
            'http_status' => $result->status,
            'duration_ms' => $result->durationMs,
            'revision' => $parsed instanceof ParsedProfile ? $parsed->revision : null,
        ];

        if ($decision === null) {
            $gate->recordSuccess($refresh->account_id);
            RefreshLog::event($outcome === WriteOutcome::RevisionConflict ? 'refresh.failed' : 'refresh.finished',
                $log + ['reason' => $admission->state === 'probe' ? 'probe succeeded, account reopened' : null],
                $outcome === WriteOutcome::RevisionConflict ? 'error' : 'info');

            return;
        }

        if ($decision->pauseAccount) {
            $gate->pause($refresh->account_id, $decision->delaySeconds);
            RefreshLog::event('account.paused', $log + ['retry_delay' => $decision->delaySeconds, 'reason' => $decision->reason],
                $parsed->code === ParseFailure::ACCOUNT_ERROR ? 'critical' : 'warning');
        }

        if ($decision->retry) {
            $this->releaseWithLog($decision->delaySeconds, $decision->reason, $log,
                $parsed->code === ParseFailure::INVALID_RESPONSE ? 'error' : 'warning');

            return;
        }

        $scheduler->failRefresh($refresh, $decision->reason, $decision->permanent);
        RefreshLog::event('refresh.failed', $log + ['reason' => $decision->reason], 'error');
    }

    private function wait(Admission $admission, array $log): void
    {
        $delay = $admission->state === 'paused'
            ? Backoff::plusJitter($admission->waitSeconds, 2)
            : Backoff::seconds(1, 2, 2);

        $this->releaseWithLog($delay, $admission->state === 'paused' ? 'account_paused' : 'probe_in_flight', $log, 'debug');
    }

    private function releaseWithLog(int $seconds, string $reason, array $log, string $level = 'info'): void
    {
        $this->release($seconds);
        RefreshLog::event('refresh.released', $log + ['retry_delay' => $seconds, 'reason' => $reason], $level);
    }

    /** Deliveries that never reached `finally` (timeout kill, SIGKILL). Releases don't count. */
    private function crashedTooOften(): bool
    {
        $key = "refresh:{$this->refreshId}:open_deliveries";
        Cache::add($key, 0, now()->addDay());

        return Cache::increment($key) > self::MAX_CRASHED_DELIVERIES;
    }

    private function deliveryFinished(): void
    {
        Cache::decrement("refresh:{$this->refreshId}:open_deliveries");
    }

    private function logContext(?Refresh $refresh): array
    {
        return [
            'account_id' => $refresh?->account_id,
            'profile_id' => $refresh?->profile_id,
            'refresh_id' => $this->refreshId,
            'job_uuid' => $this->job?->uuid(),
            'delivery' => $this->job ? $this->attempts() : null,
        ];
    }
}
