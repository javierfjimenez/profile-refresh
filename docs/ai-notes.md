# AI notes

Places where the plan or an AI suggestion was wrong, incomplete or unverified,
and what was checked. Source material for `AI.md`.

## Phase 0 (2026-12-23)

- **Redis was assumed, not present.** The plan checks `redis-cli ping`, but no
  Redis server or client was installed on this machine (`redis-cli: command not
  found`, port 6379 closed). The `phpredis` extension was there; the server was not.
- **Laravel 13 defaults differ from the plan's `.env.example`.** A new project
  ships `QUEUE_CONNECTION=database` and `CACHE_STORE=database`; Scout defaults
  to the `collection` driver. All three were changed explicitly.
- **Tests do not use the file database.** `phpunit.xml` sets
  `DB_DATABASE=:memory:`, `QUEUE_CONNECTION=sync` and `CACHE_STORE=array`, so
  the WAL / busy_timeout settings and Redis are not exercised by the default
  suite. The two-process concurrency test (phase 3) must use a file database.
- **PHP version.** The plan says PHP 8.3 or higher; the machine runs PHP 8.5.13
  (Herd). Laravel 13.49.0 was installed.

## Plan vs. task statement (checked 2026-12-23 against the task statement on Notion)

- **Submission format.** The plan says to send the zip to join@fansapi.com.
  The task asks for an email with a *download link* to `Firstname_Lastname.zip`.
- **Time budget.** The task gives six to seven hours including setup and says
  to submit when the time is up. The plan only had a calendar deadline.
- **Stricter likes validation is our choice.** The task rejects "negative or
  non-numeric" values. Rejecting decimals and numeric strings such as
  `"120000"` goes further and must be documented as a decision.
- **`revision_conflict` is defensive only.** The task defines revision as
  strictly increasing per profile, so "same revision, different likes" should
  never happen. It is kept as a guard against a broken upstream.
- **Confirmed by the task:** 24 h / 72 h thresholds with 100,000 in the 72 h
  group, the two response formats, the broken handler, 429 without Retry-After,
  500 with an empty body, the before/after metrics and the replay after a write.
- **Scout:** required in "Setup", while "search" is listed as not required.
  Kept at minimal use (`profile:search`).

## Project location

- The plan placed the project in `~/Herd/profile-refresh`. Javier asked for it
  in `~/Documents/Projects/Portafolio/profile-refresh` instead. The folder was
  moved (history kept), caches cleared and the test suite re-run: 2 passed.

## Phase 1: plan vs. FansAPI docs (see `docs/fansapi-api.md`)

- The plan guessed `data.favoritedCount` for likes. The docs list both
  `favoritedCount` and `favoritesCount` without explaining them. Still to be
  confirmed against the public profile with a live call.
- The plan's derived revision uses `_meta._cache.cached_at`. The docs show that
  field only on cache hits, and it is the provider's clock, while the request
  start is our clock. Mixing both under one source can misorder observations.
- No `Retry-After` is documented for 429, which matches the incident in the task.
- `fresh=true` is opt-in (`--fresh`) because its credit cost is not documented
  and the free plan has 100 credits.
- Javier's `.env` had an empty `APP_KEY` after the update (likely copied from
  `.env.example`). Regenerated with `php artisan key:generate`; the value was
  never printed.

## Phase 1: live result

- First live call was run by Javier in his own terminal (HTTP 200, cached,
  0 credits). One more cached call (0 credits) recorded the evidence and the
  fixture.
- The live body has a third candidate field the plan and the docs example did
  not mention as likes: `reactedCount`, equal to `favoritedCount` (617505).
  `favoritesCount` is 17, so it is likes given, not received.
- `subscribersCount` and `lastSeen` are null for this profile: optional fields
  must not be treated as required.
- Memory: `memory_get_peak_usage(true)` reports 30 MB for the whole artisan
  process; `/usr/bin/time -l` reports 65 MB max RSS (43.9 MB peak footprint).
  The response itself is about 4.6 KB.
- The fixture drops the free-text bio (`about`); no test needs it.
- **Checked by Javier personally:** the public profile page shows 617.5K likes,
  matching `favoritedCount`; photo, video, post, media and stream counts match
  too. `reactedCount` has the same value, so the choice of `favoritedCount`
  rests on the field name in the FansAPI docs, not on this data.

## Phase 2: reproducing the incident

- **Assumption, not in the task:** the broken handler also writes the
  response's `revision` without comparing it. The task only says it reads
  top-level `likes`, defaults to 0 and marks every response a success. Without
  this assumption the "older response arrives last" case could not overwrite
  data in the reproduction. Stated in the handler's docblock.
- A model relation named `refresh()` would have shadowed Eloquent's own
  `Model::refresh()`; renamed to `refreshRequest()`.

## Phase 3: protecting the data

- **Plan correction applied:** refreshes and profiles are created with
  `INSERT ... ON CONFLICT (column) DO NOTHING` instead of `insertOrIgnore`.
  In SQLite `INSERT OR IGNORE` also hides NOT NULL and foreign key errors.
- **Decision on an ambiguity in the plan:** `revision_conflict` closes the
  refresh as `failed` (no retry: retrying the same revision cannot fix it);
  `unchanged` closes it as `succeeded`.
- **Failures leave the refresh pending.** Whether to retry belongs to the job
  (phase 4); the writer only records the attempt and the counters.
- **First version of the concurrency test was flaky by design:** it asserted
  that both processes won at least one write, which depends on luck. Replaced
  with an assertion that the two write windows overlap in time. Ran 8 times,
  all green.
- **What the race shows:** with the safe handler the final row is always
  revision 200 (the newest) with likes 200000 (its own value). With the broken
  handler the same race ended on revision 101: an older answer won.
- **What it does not show:** only SQLite on one machine. With PostgreSQL the
  same conditional UPDATE is the guarantee, but the follow-up reads that label
  an outcome `unchanged` / `stale` could see a concurrent commit; the data
  stays correct, only the label could differ.

## Phase 4: queue, retries and isolation

- **Plan gap:** a cap on `attempts()` cannot tell a worker crash from a
  release (both increment it). Crashes are counted instead as deliveries that
  started but never reached `finally` (cache counter), max 3.
- **Plan gap:** `retryUntil()` is evaluated at dispatch and stored in the
  payload, so the job carries the refresh's `expires_at` as a constructor
  argument.
- **Bug caught in my own config edit:** the first rewrite of
  `config/horizon.php` cut the `environments` array in the middle and the app
  stopped booting. Found by running the suite, fixed before commit.
- **Test helper name clash:** a test helper called `run()` collided with
  PHPUnit's final `TestCase::run()`. Renamed.
- **Horizon pool:** `balance=simple` with min = max = 4 processes; `auto`
  would scale and make workload runs not repeatable. Checked in Horizon's
  `SupervisorOptions` that `simple` disables auto-scaling.
- **Known limit:** paused jobs are released and re-fetched from Redis until the
  pause ends. With millions of paused jobs that churn costs Redis and worker
  time; the next step would be to admit only a bounded number of jobs per
  account into Redis and keep the rest in the database.
- **Tests need Redis** (database 15, flushed per test). They skip, not fail,
  when Redis is down.
- **Commit mistake caught:** a shell variable holding several paths was not
  split by zsh, so three planned commits landed as one. Undone locally (not
  pushed) and recommitted separately.

## Phase 5: live profile through the queue

- **Bug caught:** `Carbon::parse('')` returns the current time instead of
  failing, so a cache hit with an empty `cached_at` would have become "now"
  and won over newer data. `cached_at` is checked before parsing; covered by a
  test.
- **Bug caught:** the first `--queue` version relied on `wasRecentlyCreated`,
  which is never set on a model loaded with `find()`; it would never have
  dispatched. Rewritten to use the return value of `request()`.
- **Test mistake caught:** `Http::fake()` adds stubs and the first match wins,
  so re-faking inside a test kept returning the 200 fixture. Switched to a
  sequence.
- **Decision:** the parser takes the profile's source, it does not guess the
  shape from the body; `profiles.source` keeps the two revision kinds apart.
- **Decision:** a FansAPI answer whose `data.username` differs from the
  requested profile is rejected.
- **Not verified:** a cache-miss response (`is_cached: false`) from the real API.
  Only cache hits were observed; the miss path is tested with a modified fixture.

## Phase 6: before / after workload

- **The workload exposed a design flaw in my phase 4 code.** With
  `Redis::funnel(...)->block(0)` (as the plan specified) and Horizon's default
  `sleep` of 3 s, the healthy account b took 18.2 s for 20 jobs of 100 ms:
  its jobs bounced 60 times against b's own 2-slot funnel. Fixed with
  `block(1)` and `sleep: 1`; b now finishes in 1.8–3.8 s. The first run is
  kept in `docs/evidence/06-runs/` and described in `06-before-after.md`.
- **Plan correction:** "block(0) so the worker never waits" assumed waiting is
  the expensive part. Here bouncing was: release + delayed set + worker sleep.
  A paused account never reaches the funnel, so the 1 s wait only applies to
  accounts that are working.
- **"before" empties its queue faster** (about 1–2 s vs 15–21 s for account a)
  because it never retries. Reported as is, per the plan.
- **Cleanup bug in my script:** killing the PHP built-in server's parent pid
  left its 8 worker children running. Stopped them and switched the trap to
  `pkill -f` on the server command.
- **Not measured:** memory under the workload, and anything beyond 60 jobs on
  one machine.

## Phase 7: worker crash

- **Deviation from the plan:** the plan suggested a short `retry_after` for the
  crash test. I kept the real values (60 s) instead of a scaled copy of every
  timeout, so the test checks the production contract; it costs one minute.
- **Test mistake caught:** reopening a refresh with `$model->update()` did
  nothing because the in-memory model still had the old `pending` value, so
  Eloquent saw no change. Switched to a query update.
- **Failpoint safety:** `Failpoint::arm()` throws outside local/testing and
  `crashIfArmed()` is inert there; both covered by tests.

## Resubmission (2026-12-24): identity, zero repair, direct OnlyFans

- **Point 1 (direct OnlyFans), declined in part.** `OnlyFansSource` makes an honest, browser-free request
  and the parser handles OnlyFans' own shape, but the live API returns HTTP 400 without a `sign` header
  computed by OnlyFans' rotating obfuscated code. Reproducing it is anti-bot circumvention; not built.
  Evidence in `docs/evidence/09-onlyfans-direct.txt`.
- **Point 3, first attempt was wrong (caught by tests).** A boolean `likes_validated` flag did not work:
  the broken handler never sets it, so a corrupted 0 still looked "validated". Replaced with
  `validated_likes`/`validated_revision` (the exact accepted values), so repair compares against them.
- **Point 2/3 scheduling bug fixed.** Conflicts (`revision_conflict`, `identity_conflict`) previously left
  `next_refresh_at` untouched, so a due profile was re-queued every minute. They now postpone it.
- **Identity has two layers:** parser (reject before any write) and writer (`(source, upstream_id)` unique,
  id-already-taken check). Removing either still leaves the other; verified by disabling each and re-running.
