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
 * validated_likes/validated_revision record what this writer accepted. At the same
 * revision only a 0 that differs from them may be replaced (the broken handler's signature).
 * Conflicts postpone next_refresh_at so a due profile is not re-queued every minute.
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
        // Row lock on PostgreSQL; SQLite's IMMEDIATE transaction already serialises writers.
        $stored = DB::table('profiles')->where('id', $profileId)->lockForUpdate()->first(['source', 'upstream_id']);

        if ($parsed->upstreamId !== null && $this->identityTaken($profileId, $stored, $parsed->upstreamId)) {
            return $this->conflict($profileId, WriteOutcome::IdentityConflict, 'upstream id belongs to another profile',
                RefreshScheduler::RETRY_AFTER_PERMANENT_FAILURE_HOURS, $now);
        }

        $successFields = [
            'validated_likes' => $parsed->likes,
            'validated_revision' => $parsed->revision,
            'last_attempt_at' => $now,
            'last_success_at' => $now,
            'next_refresh_at' => $this->scheduler->nextRefreshAt($parsed->likes, $now),
            'updated_at' => $now,
        ];
        $dataFields = array_filter([
            'likes' => $parsed->likes,
            'revision' => $parsed->revision,
            'data' => json_encode($parsed->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'name' => $parsed->name,
            'upstream_id' => $parsed->upstreamId,
        ], fn ($v) => $v !== null);

        $applied = DB::table('profiles')
            ->where('id', $profileId)
            ->where(fn ($q) => $q->whereNull('revision')->orWhere('revision', '<', $parsed->revision))
            ->update($successFields + $dataFields);

        if ($applied === 1) {
            return WriteOutcome::Applied;
        }

        // Same revision and likes: confirmation (validates a legitimate 0 too).
        $confirmed = DB::table('profiles')
            ->where('id', $profileId)
            ->where('revision', $parsed->revision)
            ->where('likes', $parsed->likes)
            ->update($successFields);

        if ($confirmed === 1) {
            return WriteOutcome::Unchanged;
        }

        // Same revision, stored 0 this writer never accepted: corrupted, replace it.
        $repaired = DB::table('profiles')
            ->where('id', $profileId)
            ->where('revision', $parsed->revision)
            ->where('likes', 0)
            ->where(fn ($q) => $q->whereNull('validated_revision')
                ->orWhere('validated_revision', '!=', $parsed->revision)
                ->orWhere('validated_likes', '!=', 0))
            ->update($successFields + $dataFields);

        if ($repaired === 1) {
            return WriteOutcome::Repaired;
        }

        $storedRevision = DB::table('profiles')->where('id', $profileId)->value('revision');

        if ((int) $storedRevision === $parsed->revision) {
            return $this->conflict($profileId, WriteOutcome::RevisionConflict, 'same revision with different likes',
                RefreshScheduler::RETRY_AFTER_TEMPORARY_FAILURE_HOURS, $now);
        }

        // Stale: newer data already accepted; keep last_success_at and next_refresh_at.
        DB::table('profiles')->where('id', $profileId)->update(['last_attempt_at' => $now, 'updated_at' => $now]);

        return WriteOutcome::Stale;
    }

    /** Stored id differs (bound since parsing), or another profile of the source owns it. */
    private function identityTaken(int $profileId, object $stored, string $upstreamId): bool
    {
        if ($stored->upstream_id !== null) {
            return (string) $stored->upstream_id !== $upstreamId;
        }

        return DB::table('profiles')
            ->where('source', $stored->source)
            ->where('upstream_id', $upstreamId)
            ->where('id', '!=', $profileId)
            ->exists();
    }

    private function conflict(int $profileId, WriteOutcome $outcome, string $message, int $retryHours, CarbonImmutable $now): WriteOutcome
    {
        $this->writeFailure($profileId, new ParseFailure($outcome->value, $message, 200), $now);
        DB::table('profiles')->where('id', $profileId)->update(['next_refresh_at' => $now->addHours($retryHours)]);

        return $outcome;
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
            'likes' => $parsed instanceof ParsedProfile ? $parsed->likes : null,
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
            WriteOutcome::Applied, WriteOutcome::Unchanged, WriteOutcome::Repaired => [Refresh::SUCCEEDED, null],
            WriteOutcome::Stale => [Refresh::SUPERSEDED, null],
            WriteOutcome::RevisionConflict, WriteOutcome::IdentityConflict => [Refresh::FAILED, $outcome->value],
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
