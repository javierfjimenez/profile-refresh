<?php

namespace App\Profiles;

use App\Models\Account;
use App\Models\Profile;
use App\Models\Refresh;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Refresh intervals and refresh rows (at most one pending per profile). */
final class RefreshScheduler
{
    /** > threshold: 24 h, <= threshold: 72 h. */
    public const HIGH_LIKES_THRESHOLD = 100_000;

    public const HIGH_LIKES_INTERVAL_HOURS = 24;

    public const DEFAULT_INTERVAL_HOURS = 72;

    /** next_refresh_at delay after a final failure. */
    public const RETRY_AFTER_TEMPORARY_FAILURE_HOURS = 1;

    public const RETRY_AFTER_PERMANENT_FAILURE_HOURS = 24;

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

    /** Find-or-create decided by the unique index on username (race-safe). */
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

    /** Returns null if the profile already has a pending refresh. */
    public function request(Profile $profile): ?Refresh
    {
        $now = CarbonImmutable::now();
        $id = (string) Str::uuid7();

        // Not insertOrIgnore: SQLite's OR IGNORE also hides NOT NULL / FK errors.
        $inserted = DB::affectingStatement(
            'insert into refreshes (id, account_id, profile_id, status, active_key, queued_at, expires_at, created_at, updated_at)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?)
             on conflict (active_key) do nothing',
            [$id, $profile->account_id, $profile->id, Refresh::PENDING, $profile->id,
                $now, $now->addMinutes(self::REFRESH_TTL_MINUTES), $now, $now],
        );

        return $inserted === 1 ? Refresh::find($id) : null;
    }

    /** @return list<Refresh> */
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

    /** Releases profiles whose refresh was never dispatched or never finished. */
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

    /** Keeps last_success_at; without this the scheduler would retry every minute. */
    public function postponeAfterFailure(Profile $profile, bool $permanent): void
    {
        $hours = $permanent ? self::RETRY_AFTER_PERMANENT_FAILURE_HOURS : self::RETRY_AFTER_TEMPORARY_FAILURE_HOURS;

        DB::table('profiles')->where('id', $profile->id)->update([
            'next_refresh_at' => CarbonImmutable::now()->addHours($hours),
            'updated_at' => CarbonImmutable::now(),
        ]);
    }

    /** Returns false if the refresh was already closed. */
    public function failRefresh(Refresh $refresh, string $code, bool $permanent): bool
    {
        return DB::transaction(function () use ($refresh, $code, $permanent) {
            $now = CarbonImmutable::now();

            $closed = DB::table('refreshes')
                ->where('id', $refresh->id)
                ->where('status', Refresh::PENDING)
                ->update([
                    'status' => Refresh::FAILED,
                    'failure_code' => $code,
                    'active_key' => null,
                    'finished_at' => $now,
                    'updated_at' => $now,
                ]);

            if ($closed === 1) {
                $this->postponeAfterFailure($refresh->profile, $permanent);
            }

            return $closed === 1;
        });
    }
}
