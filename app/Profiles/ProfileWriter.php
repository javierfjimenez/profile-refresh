<?php

namespace App\Profiles;

use App\Models\Profile;
use App\Models\Refresh;
use App\Models\RefreshAttempt;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Data guarantee: UPDATE ... WHERE revision IS NULL OR revision < ? (atomic).
 * Profile, attempt row and refresh status are written in one transaction.
 * Query-builder updates skip Eloquent events: with an external Scout engine,
 * call ->searchable() after Applied.
 */
final class ProfileWriter
{
    public function __construct(private readonly RefreshScheduler $scheduler) {}

    /**
     * @param  array{job_uuid?: ?string, delivery?: int, retry_delay?: ?int}  $context
     */
    public function write(
        Profile $profile,
        FetchResult $result,
        ParsedProfile|ParseFailure $parsed,
        ?Refresh $refresh = null,
        array $context = [],
    ): WriteOutcome {
        return DB::transaction(function () use ($profile, $result, $parsed, $refresh, $context) {
            $now = CarbonImmutable::now();

            $outcome = $parsed instanceof ParsedProfile
                ? $this->writeParsed($profile->id, $parsed, $now)
                : $this->writeFailure($profile->id, $parsed, $now);

            if ($refresh !== null) {
                $this->recordAttempt($refresh, $result, $parsed, $outcome, $context, $now);
            }

            return $outcome;
        });
    }

    private function writeParsed(int $profileId, ParsedProfile $parsed, CarbonImmutable $now): WriteOutcome
    {
        $successFields = [
            'last_attempt_at' => $now,
            'last_success_at' => $now,
            'next_refresh_at' => $this->scheduler->nextRefreshAt($parsed->likes, $now),
            'updated_at' => $now,
        ];

        $applied = DB::table('profiles')
            ->where('id', $profileId)
            ->where(fn ($q) => $q->whereNull('revision')->orWhere('revision', '<', $parsed->revision))
            ->update($successFields + array_filter([
                'likes' => $parsed->likes,
                'revision' => $parsed->revision,
                'data' => json_encode($parsed->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'name' => $parsed->name,
                'upstream_id' => $parsed->upstreamId,
            ], fn ($v) => $v !== null));

        if ($applied === 1) {
            return WriteOutcome::Applied;
        }

        // Same revision and likes: confirmation, still one conditional statement.
        $confirmed = DB::table('profiles')
            ->where('id', $profileId)
            ->where('revision', $parsed->revision)
            ->where('likes', $parsed->likes)
            ->update($successFields);

        if ($confirmed === 1) {
            return WriteOutcome::Unchanged;
        }

        $stored = DB::table('profiles')->where('id', $profileId)->value('revision');

        if ((int) $stored === $parsed->revision) {
            $this->writeFailure($profileId, new ParseFailure(
                WriteOutcome::RevisionConflict->value,
                'same revision with different likes',
                200,
            ), $now);

            return WriteOutcome::RevisionConflict;
        }

        // Stale: newer data already accepted; keep last_success_at and next_refresh_at.
        DB::table('profiles')->where('id', $profileId)->update(['last_attempt_at' => $now, 'updated_at' => $now]);

        return WriteOutcome::Stale;
    }

    private function writeFailure(int $profileId, ParseFailure $failure, CarbonImmutable $now): WriteOutcome
    {
        DB::table('profiles')->where('id', $profileId)->update([
            'last_attempt_at' => $now,
            'last_failure_at' => $now,
            'last_failure_code' => $failure->code,
            'last_failure_message' => mb_substr($failure->message, 0, 255),
            'updated_at' => $now,
        ]);

        return WriteOutcome::Failed;
    }

    private function recordAttempt(
        Refresh $refresh,
        FetchResult $result,
        ParsedProfile|ParseFailure $parsed,
        WriteOutcome $outcome,
        array $context,
        CarbonImmutable $now,
    ): void {
        RefreshAttempt::create([
            'refresh_id' => $refresh->id,
            'job_uuid' => $context['job_uuid'] ?? null,
            'delivery' => $context['delivery'] ?? 1,
            'outcome' => $parsed instanceof ParseFailure ? $parsed->code : $outcome->value,
            'http_status' => $result->status,
            'revision' => $parsed instanceof ParsedProfile ? $parsed->revision : null,
            'duration_ms' => $result->durationMs,
            'retry_delay' => $context['retry_delay'] ?? null,
        ]);

        $counter = match ($parsed instanceof ParseFailure ? $parsed->code : null) {
            ParseFailure::RATE_LIMITED => 'rate_limited_count',
            ParseFailure::SERVER_ERROR, ParseFailure::TRANSPORT_ERROR => 'transient_count',
            ParseFailure::INVALID_RESPONSE => 'invalid_count',
            default => null,
        };

        $increments = ['upstream_attempts' => DB::raw('upstream_attempts + 1')];
        if ($counter !== null) {
            $increments[$counter] = DB::raw("{$counter} + 1");
        }

        // Failures stay pending: retry or fail is decided by the job.
        $close = match ($outcome) {
            WriteOutcome::Applied, WriteOutcome::Unchanged => [Refresh::SUCCEEDED, null],
            WriteOutcome::Stale => [Refresh::SUPERSEDED, null],
            WriteOutcome::RevisionConflict => [Refresh::FAILED, WriteOutcome::RevisionConflict->value],
            WriteOutcome::Failed => null,
        };

        if ($close !== null) {
            $increments += [
                'status' => $close[0],
                'failure_code' => $close[1],
                'active_key' => null,
                'finished_at' => $now,
            ];
        }

        DB::table('refreshes')
            ->where('id', $refresh->id)
            ->where('status', Refresh::PENDING)
            ->update($increments + ['updated_at' => $now]);
    }
}
