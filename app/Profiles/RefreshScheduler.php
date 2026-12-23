<?php

namespace App\Profiles;

use App\Models\Account;
use App\Models\Profile;
use App\Models\Refresh;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Decides when profiles are refreshed and makes sure each profile has at most
 * one pending refresh.
 */
final class RefreshScheduler
{
    /** Strictly above this many likes: refresh every 24 h. At or below: 72 h. */
    public const HIGH_LIKES_THRESHOLD = 100_000;

    public const HIGH_LIKES_INTERVAL_HOURS = 24;

    public const DEFAULT_INTERVAL_HOURS = 72;

    /** After a failure that will not be retried, try again later instead of every minute. */
    public const RETRY_AFTER_TEMPORARY_FAILURE_HOURS = 1;

    public const RETRY_AFTER_PERMANENT_FAILURE_HOURS = 24;

    /** A pending refresh older than this is expired and the profile released. */
    public const REFRESH_TTL_MINUTES = 30;

    public function intervalHours(int $likes): int
    {
        return $likes > self::HIGH_LIKES_THRESHOLD
            ? self::HIGH_LIKES_INTERVAL_HOURS
            : self::DEFAULT_INTERVAL_HOURS;
    }

    public function nextRefreshAt(int $likes, CarbonImmutable $from): CarbonImmutable
    {
        return $from->addHours($this->intervalHours($likes));
    }

    /**
     * Finds or creates a profile by username. Safe under concurrency: the
     * unique index on username decides, never a read-then-insert.
     */
    public function track(Account $account, string $username, string $source): Profile
    {
        $now = CarbonImmutable::now();

        DB::affectingStatement(
            'insert into profiles (account_id, username, source, created_at, updated_at)
             values (?, ?, ?, ?, ?)
             on conflict (username) do nothing',
            [$account->id, $username, $source, $now, $now],
        );

        return Profile::where('username', $username)->firstOrFail();
    }

    /**
     * Creates a pending refresh unless the profile already has one.
     * Returns null when one was already pending.
     */
    public function request(Profile $profile): ?Refresh
    {
        $now = CarbonImmutable::now();
        $id = (string) Str::uuid7();

        // ON CONFLICT on active_key only: unlike INSERT OR IGNORE it does not
        // also swallow NOT NULL or foreign key errors.
        $inserted = DB::affectingStatement(
            'insert into refreshes (id, account_id, profile_id, status, active_key, queued_at, expires_at, created_at, updated_at)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?)
             on conflict (active_key) do nothing',
            [$id, $profile->account_id, $profile->id, Refresh::PENDING, $profile->id,
                $now, $now->addMinutes(self::REFRESH_TTL_MINUTES), $now, $now],
        );

        return $inserted === 1 ? Refresh::find($id) : null;
    }

    /**
     * Requests a refresh for every profile that is due and not already pending.
     *
     * @return list<Refresh>
     */
    public function requestDue(int $limit = 500): array
    {
        $created = [];

        Profile::query()
            ->where(fn ($q) => $q->whereNull('next_refresh_at')->orWhere('next_refresh_at', '<=', CarbonImmutable::now()))
            ->whereNotExists(fn ($q) => $q->from('refreshes')->whereColumn('refreshes.active_key', 'profiles.id'))
            ->orderBy('next_refresh_at')
            ->limit($limit)
            ->get()
            ->each(function (Profile $profile) use (&$created) {
                if ($refresh = $this->request($profile)) {
                    $created[] = $refresh;
                }
            });

        return $created;
    }

    /**
     * Expires pending refreshes past their deadline and releases their
     * profiles. Covers a process dying between saving the row and dispatching
     * the job, and jobs that never finish.
     */
    public function expireOverdue(): int
    {
        $now = CarbonImmutable::now();

        return DB::table('refreshes')
            ->where('status', Refresh::PENDING)
            ->where('expires_at', '<', $now)
            ->update([
                'status' => Refresh::EXPIRED,
                'failure_code' => Refresh::EXPIRED,
                'active_key' => null,
                'finished_at' => $now,
                'updated_at' => $now,
            ]);
    }

    /**
     * After a final failure, push next_refresh_at forward without touching
     * last_success_at. Otherwise the scheduler would re-request it every minute.
     */
    public function postponeAfterFailure(Profile $profile, bool $permanent): void
    {
        $hours = $permanent ? self::RETRY_AFTER_PERMANENT_FAILURE_HOURS : self::RETRY_AFTER_TEMPORARY_FAILURE_HOURS;

        DB::table('profiles')->where('id', $profile->id)->update([
            'next_refresh_at' => CarbonImmutable::now()->addHours($hours),
            'updated_at' => CarbonImmutable::now(),
        ]);
    }
}
