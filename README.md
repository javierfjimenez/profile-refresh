# profile-refresh

A small Laravel 13 service that fetches the public OnlyFans profile `madison420ivy` through the
FansAPI REST API, refreshes profiles with Horizon workers, and reproduces and fixes the incident from the
[task statement](https://fansapi.notion.site/test-task-for-engineer-onyfansapi): workers report completed
jobs while profiles end up empty or stale, and one busy account delays the others.

Every number below comes from a recorded run in [`docs/evidence/`](docs/evidence). AI use is described in
[`AI.md`](AI.md).

## Run it

### 1. Setup (once)

Requirements: PHP 8.3+ with the `redis`, `pcntl`, `posix` and `pdo_sqlite` extensions, Composer, and
Docker (for Redis). Commands run from the project root.

```sh
composer install
cp .env.example .env              # set FANSAPI_KEY=... only if you want live FansAPI calls
php artisan key:generate
touch database/database.sqlite
php artisan migrate
docker compose up -d              # Redis on 127.0.0.1:6379 (queue, cache, account limits)
```

`.env.example` already sets `QUEUE_CONNECTION=redis`, `CACHE_STORE=redis`, `REDIS_QUEUE_RETRY_AFTER=60`,
`SCOUT_DRIVER=database` and `APP_ENV=local` (the crash test needs `local`).

### 2. Run the app

```sh
php artisan horizon               # terminal 1: the workers (dashboard at /horizon)
php artisan serve                 # terminal 2: http://127.0.0.1:8000
```

Get the real profile into the database (one FansAPI call; FansAPI caches profiles for 24 h and a cache hit
costs 0 credits):

```sh
php artisan profile:fetch madison420ivy --queue --wait=30   # stored through Horizon
php artisan profile:show madison420ivy                      # stored values, last refresh, every attempt
php artisan profile:search madison                          # Scout
php artisan profile:fetch madison420ivy                     # direct fetch: prints the fields, stores nothing
```

Then open http://127.0.0.1:8000. The page lists profiles by likes, with Scout search and a **Refresh**
button. The same data is available as JSON:

```sh
curl -s localhost:8000/api/profiles/madison420ivy
curl -s -X POST -H 'Accept: application/json' localhost:8000/api/profiles/madison420ivy/refresh
```

`POST` returns `202` with the refresh id, or `200` with `already_pending` if one is queued. It only
refreshes profiles that are already tracked (`404` otherwise), so an open endpoint cannot spend credits on
arbitrary usernames, and it allows 10 requests a minute. There is no authentication; this is a local
exercise. Refreshing madison420ivy calls FansAPI.

To try refreshes without FansAPI, use the local fake upstream (`tools/fake-upstream.php`). The account is
the username prefix, and the mode is set per account in `storage/app/fake-upstream.json` (`ok` by default):

```sh
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8099 tools/fake-upstream.php   # terminal 3
php artisan refresh:request demo-001 --account=demo                       # source: exercise
php artisan profile:show demo-001
```

Every profile with the `exercise` source (the `a-`, `b-`, `c-` and `demo-` profiles) refreshes against the
fake upstream, from the command line and from the page's Refresh button. If it is not running, those
refreshes retry, end as `failed` (`transport_error_retries_exhausted`) and keep the stored likes: that is
the failure handling working, not a bug.

To try the direct OnlyFans source (see "Direct OnlyFans retrieval" below for why it stops at 400):

```sh
php artisan refresh:request madison420ivy --account=of --source=onlyfans
php artisan profile:show madison420ivy   # last_failure: client_error (HTTP 400, no signature)
```

### 3. Run the tests

```sh
docker compose up -d              # first: the job, account gate and replay tests use Redis (database 15)
php artisan test                  # 206 tests, about 5 s; none call the real API
vendor/bin/phpunit --testdox      # readable list, as in docs/evidence/08-final-test-run.txt
php artisan test --filter=RefreshRegressionTest   # one class or test name
```

Tests that need Redis are skipped, not failed, if it is down. HTTP is faked
(`Http::preventStrayRequests()`), so tests never reach FansAPI, even with a key in `.env`. They run on an
in-memory database, Redis database 15 and their own log file, so they do not touch the app's data.

| Requirement | Tests |
|---|---|
| The response-format bug, failed requests, older response last (the 19 incident cases) | `tests/Feature/Incident/RefreshRegressionTest.php` |
| Validation: both formats, missing / zero / negative / non-numeric likes | `tests/Unit/Profiles/ProfileParserTest.php` |
| The real FansAPI response (sanitized fixture) | `tests/Unit/Profiles/FansApiParserTest.php`, `tests/Feature/Profiles/LiveProfileFlowTest.php` |
| Conditional write, distinct attempt / success / failure fields | `tests/Feature/Profiles/ProfileWriterTest.php` |
| Two real processes racing on one database | `tests/Feature/Profiles/ConcurrentWritesTest.php` |
| 24 h / 72 h schedule, no duplicate pending work, no duplicate profiles | `tests/Feature/Profiles/RefreshSchedulerTest.php` |
| Retries by failure type, retry limits, backoff | `tests/Unit/Refresh/`, `tests/Feature/Refresh/RefreshProfileJobTest.php` |
| Account pause, concurrency limit, single probe | `tests/Feature/Refresh/AccountGateTest.php` |
| Replay after the write, crash failpoint guard | `tests/Feature/Refresh/ReplayAfterWriteTest.php`, `FailpointTest.php` |
| Timeout order (HTTP < job < worker < `retry_after`) | `tests/Unit/Refresh/TimeoutOrderTest.php` |
| Web page and JSON routes | `tests/Feature/Http/` |

### 4. Reproduce the scenarios

The broken handler and the fix, on the same five cases (in-memory database, no network):

```sh
php artisan incident:broken-handler                  # what the broken handler stores
php artisan incident:broken-handler --handler=safe   # same cases, fixed
```

The scripts below start their own fake upstream and Horizon and stop them when they finish, so **stop
your own `php artisan horizon` first**. They need Redis running.

```sh
tools/run-workload.sh 3      # before/after, 3 runs each, then the report (deletes accounts a and b first)
tools/crash-test.sh          # SIGKILL a worker after commit, wait ~60 s for the redelivery
tools/race-writers.sh safe   # two processes writing revisions at once (also: broken)
```

Their recorded outputs are in `docs/evidence/`. Logs: `storage/logs/refresh.log` (one JSON line per event).

## The incident

**Cause.** The handler read `likes` from the top level of the response, defaulted a missing value to 0,
ignored the HTTP status and marked every response a successful refresh. When the upstream moved `likes`
into a `profile` object, every refresh wrote 0. A 429 or an empty 500 also wrote 0, and an older
response arriving late overwrote newer data. No deployment was needed for this to start: the upstream
changed.

**Evidence** ([02-broken-handler.txt](docs/evidence/02-broken-handler.txt)), starting from 120,000 likes, revision 10:

| Response | Broken handler stores | Counted as success |
|---|---|---|
| old format `likes: 120000, revision: 10` | 120000 / r10 | yes |
| new format `profile.likes: 121000, revision: 11` | **0** / r11 | yes |
| 429 without Retry-After | **0** / r10 | yes |
| 500 with an empty body | **0** / r10 | yes |
| revision 10 arriving after 11 | **120000 / r10** | yes |

The regression tests were written against the broken handler first and failed, 17 of 19
([03-failing-tests.txt](docs/evidence/03-failing-tests.txt)).

**Fix.**
- `ProfileParser` validates before anything is stored. It accepts both formats, requires a JSON integer
  `likes >= 0` (0 is valid; missing, null, negative, decimal, boolean, text and numeric strings are
  rejected, which is stricter than the task asks), requires an integer revision, rejects disagreeing
  formats and never parses a non-200.
- `ProfileWriter` writes with one conditional statement, `UPDATE ... WHERE revision IS NULL OR revision < ?`.
  The profile, the attempt row and the refresh status change in one transaction. An equal revision with
  equal likes is `unchanged` (success), an equal revision with different likes is `revision_conflict`,
  and an older revision is `stale` (it changes nothing, not even `last_success_at`).
- `last_attempt_at`, `last_success_at` and `last_failure_*` are kept separate, so a failure never looks
  like a refresh.
- Uniqueness is decided by the database: one profile per username, and one pending refresh per profile
  (`refreshes.active_key` is unique, with `INSERT ... ON CONFLICT DO NOTHING`).
- Scheduling: above 100,000 likes every 24 h, otherwise (100,000 included) every 72 h. A final failure
  postpones the next refresh (1 h temporary, 24 h permanent) without touching `last_success_at`. Refreshes
  stuck past `expires_at` are expired and release the profile.
- The same 19 tests pass against the fix with only `handler()` changed. Two real processes writing 95
  shuffled revisions each to one SQLite file ended on revision 200 of 200; the broken handler ended on
  revision 101 ([04-passing-tests.txt](docs/evidence/04-passing-tests.txt)). The same race runs as a test
  in the suite.

Query-builder updates skip Eloquent events. With Scout's `database` driver that does not matter; with
Meilisearch or Algolia, call `->searchable()` after an applied write.

## Direct OnlyFans retrieval, and why it stops at the signature

`OnlyFansSource` fetches the profile the way the task asks for it: `GET
https://onlyfans.com/api2/v2/users/{username}`, one browser-free HTTP request, an honest `User-Agent` and
**no** forged credentials. It is wired into the same pipeline (`source = onlyfans`) and `ProfileParser`
reads OnlyFans' own shape (fields at the top level, no cache metadata, so revision = request start). A
legitimate 200 is parsed and persisted end to end; this is covered by tests against a real-shape fixture
(`OnlyFansSourceTest`, `tests/Fixtures/onlyfans/madison420ivy.json`).

What a plain request actually returns ([09-onlyfans-direct.txt](docs/evidence/09-onlyfans-direct.txt)):

| Request | Result |
|---|---|
| `onlyfans.com/madison420ivy` (HTML) | 200, but an empty SPA shell — no profile data in the markup |
| `onlyfans.com/api2/v2/users/madison420ivy` | **400** `{"error":{"code":0,...}}` without a `sign` header |

The API gates every request behind a `sign` header (plus `app-token`, `x-bc` and a session) computed by
OnlyFans' rotating, obfuscated client code. Producing a valid `sign` means reverse-engineering and
replicating that anti-bot signing — the exact service a provider like FansAPI maintains. **This project
does not forge that signature or evade bot detection**, so direct retrieval reaches the upstream and is
cleanly classified (`client_error`, a permanent failure) but cannot read the profile without that step.
The code path is complete and verified up to the signature; the signature is the deliberate gap.

The live, end-to-end retrieval below therefore runs through `FansApiSource`, a supported API with
authentication and metering, which maintains that signing legitimately on its side.

## The real profile

`FansApiSource` makes one HTTP request: `GET https://app.fansapi.com/api/profiles/{username}` with a
Bearer key, `connectTimeout(3)`, `timeout(10)` and no browser.

- **Likes field.** The docs list `favoritedCount`, `favoritesCount` and (in the live body) `reactedCount`
  without explaining them. The live response had `favoritedCount = 617505`, `reactedCount = 617505` and
  `favoritesCount = 17`. The public page showed 617.5K likes, plus matching photo, video, post and media
  counts. `favoritedCount` is used; `reactedCount` has the same value and is an open question.
- **No revision upstream.** The revision is the observation time in ms: `_meta._cache.cached_at` on a
  cache hit, the request start on a miss. This is weaker than a provider revision because it depends on
  clocks (the provider's for hits, ours for misses). `profiles.source` keeps it apart from the exercise
  revisions.
- **Identity.** The response's `id` and `username` are compared exactly with the stored profile; a mismatch
  is `identity_mismatch` (permanent, not retried). The first response binds the id, `(source, upstream_id)`
  is unique, and an id already held by another profile is `identity_conflict`
  (`IdentityValidationTest`).
- **Corrupted-zero repair.** `validated_likes` / `validated_revision` record what the validating writer
  accepted. At the same revision, a stored `0` that differs from them (the broken handler's signature) is
  replaced (`repaired`); a validated `0` is kept, and a conflicting value is a `revision_conflict`.
  Conflicts postpone `next_refresh_at` instead of leaving the profile due and re-queued every minute.
  `php artisan refresh:repair-zeros` makes every unproven zero due after a deploy (`CorruptedZeroRepairTest`).
- **Result** ([05-live-queued.txt](docs/evidence/05-live-queued.txt)): stored through Horizon in one
  call: 617,505 likes, 89 fields, next refresh in 24 h.
- **Memory.** The response is about 4.6 KB and is decoded once. The one-off command peaks at 30 MB of PHP
  heap (`memory_get_peak_usage(true)`) and 65 MB RSS (`/usr/bin/time -l`), which is mostly booting Laravel
  ([01-live-fetch.txt](docs/evidence/01-live-fetch.txt)). Horizon workers are long-lived at 56–71 MB RSS each.
- **Limits.** Free plan: 100 credits and 60 requests/minute. Cached data can be up to 24 h old. Only cache
  hits were observed live; the cache-miss path is tested with a modified fixture. Tests use a sanitized copy of
  the real response (`tests/Fixtures/fansapi/madison420ivy.json`) and `Http::preventStrayRequests()`.

## Queue, retries and isolation

```text
HTTP 10 s  <  job 20 s  <  worker 30 s  <  Redis retry_after 60 s
              overlap lock 45 s, account funnel slot 25 s: longer than the job, shorter than retry_after
```

- The job `$timeout` (20 s) wins over the worker's (30 s). If `retry_after` were shorter than the time a job
  can run, Redis would hand the job to a second worker while the first is still on it.
  `TimeoutOrderTest` fails if this order breaks.
- **Two workers on the same attempt.** `WithoutOverlapping` keyed by refresh id reduces double work. The
  lock expires (45 s) before Redis redelivers (60 s), so a crashed worker's lock does not block the retry.
  The guarantee on the data is the conditional UPDATE, not the lock.
- **Failures are handled differently, with bounded retries.** Limits count real upstream calls stored on
  the refresh row, not `attempts()`, because `release()` increments `attempts()` too.

| Case | Handling | Upstream calls |
|---|---|---|
| 429 without Retry-After | pause the account, exponential backoff with equal jitter | 8 |
| 429 with Retry-After | pause for Retry-After + 0–3 s | 8 |
| timeout, connection error, 5xx | exponential backoff with equal jitter | 5 |
| 200 with an invalid body | retry once after ~30 s, logged as error (possible contract change) | 2 |
| 404, 410, other 4xx | permanent failure, next try in 24 h | 1 |
| 401, 402, 403 | pause the account 15 min, critical log; the profile is retried in 1 h | 1 |

  `retryUntil()` is the refresh's `expires_at` (30 min), and a job that keeps killing its worker is
  stopped after 3 crashed deliveries.
- **Account isolation** (`AccountGate`, Redis). A per-account `Redis::funnel` allows 2 concurrent calls and
  waits at most 1 s for a slot. A 429 sets `paused_until`; that account's other jobs are released without
  calling the upstream. When the pause ends, a single probe request goes through: success reopens the
  account, another 429 extends the pause. Horizon runs a fixed pool of 4 processes (`balance: simple`).
- **Logs.** One JSON line per state change in `storage/logs/refresh.log`, with `event`, `account_id`,
  `profile_id`, `refresh_id`, `job_uuid`, `delivery`, `upstream_attempt`, `outcome`, `http_status`,
  `duration_ms`, `revision`, `retry_delay` and `reason`. Fields are whitelisted: no headers, keys or bodies.

## Before and after

Two accounts against a local fake upstream (`tools/fake-upstream.php`): account a has 40 jobs and gets 429
without Retry-After for 10 s, then 200; account b has 20 jobs and always gets 200. Latency is 100 ms,
Horizon runs 4 processes on one queue, and a's jobs are queued first. Every profile starts at 120,000
likes. Three runs per mode on a MacBook Air (Darwin 27.2, arm64), PHP 8.5.13, SQLite, Redis 7.4
([06-before-after.md](docs/evidence/06-before-after.md)).

| | before (broken handler, no retries) | after |
|---|---|---|
| Declared successes | 60 / 60 | 60 / 60 |
| **Verified updates** (stored = last valid value sent) | **0 / 60** | **60 / 60** |
| Profiles left at 0 likes | 60 | 0 |
| Account a: upstream calls / 429s | 40 / 40 | 43–46 / 3–6 |
| Attempts per verified update (a / b) | n/a / n/a | 1.08–1.15 / 1.00 |
| Oldest waiting job, max (a / b) | 1.7–1.9 s / 2.7–2.9 s | 15.1–21.2 s / 2.1–4.2 s |
| Account b: all refreshes finished | 1.1–2.3 s | 1.8–3.8 s |

"Before" empties its queue faster, and every refresh it reports is wrong: it never retries, so it writes 0
after each 429 and after each new-format response. "After" waits out account a's rate limit with 3–6 429s
instead of 40, while account b's 20 refreshes finish in the first few seconds (per-second log timeline in
the evidence). The first "after" run exposed a flaw in my own design: with `block(0)` and Horizon's 3 s
worker sleep, account b's jobs bounced 60 times against b's own funnel and b took 18.2 s. Fixed with
`block(1)` and `sleep: 1`; that first run is kept in the evidence.

## Worker crash

`tools/crash-test.sh` arms a local/testing-only failpoint that `SIGKILL`s the worker right after the write
commits and before the job is acknowledged, using the real timings
([07-worker-crash.txt](docs/evidence/07-worker-crash.txt)). Horizon replaced the worker. After
`retry_after` (60 s), Redis delivered the same job again (delivery 2, same job uuid). It found the refresh
already succeeded and stopped. Result: one upstream call, one attempt row, one write. A second test bypasses
the "already finished" check and shows the conditional UPDATE alone keeps the data unchanged.

Delivery is at least once and the design makes repeating safe. The test does **not** prove anything about
losing the whole machine, Redis restarts or failover, network partitions, SQLite disk durability, a crash
in the middle of the transaction, or many crashes under load.

## Scaling to 50 million jobs a day

50M/day is 579 jobs/s **on average**; peak arrivals are not known. Concurrent work is roughly
`arrivals/s × job duration × attempts per success`.

- Measured here: recorded live FansAPI calls took 0.5–1.7 s; attempts per verified update were
  1.00–1.15 in the local workload.
- *Assumed:* 1 s per job and 1.1 attempts give about 640 calls in flight on average; a peak of 3× the
  average (*assumed*) gives about 1,900. At about 60 MB per synchronous Horizon worker, that is roughly
  40–115 GB of RAM just to wait on HTTP, so the next design would run several requests per worker
  (`Http::pool` or async I/O).

What I would measure next: peak arrivals per second and per account; job duration p50/p95/p99, upstream vs.
database time; work in flight; retry amplification by failure type; database write latency and lock waits;
Redis ops per job, memory and reserved/delayed set sizes; FansAPI limits and cache-hit ratio; the largest
accounts and how much of the load they generate.

**Likely bottlenecks.** First the upstream quota: 50M uncached calls a day is about 35,000 per minute
against documented limits of 60 (Free) or 1,000 (Basic) requests per minute, and 50M credits a day.
Cache hits and the 24 h/72 h schedule reduce real calls, so the real number must be measured. Inside this
system, the next limit is SQLite's single writer: each refresh is one write transaction (profile, attempt
row, refresh). I did not measure SQLite's ceiling.

**First change.** PostgreSQL (row locks, concurrent writers; the conditional UPDATE stays the same), and
bounded admission per account: keep pending refreshes in the database and admit only N per account into
Redis, so a paused account does not churn millions of released jobs through Redis and the workers.

## Production plan

**First 15 minutes.** Compare completed jobs with `last_success_at` and with sampled stored values (completed
≠ refreshed). Break responses down by HTTP status and body shape, which is how the `profile.likes` change and
the 429s show up. Stop the broken handler writing: pause refresh dispatch or the affected account. Keep raw
payloads of failing responses for the investigation. Check which account is busy and whether it is
starving the others.

**Rollout.** Migrations only add tables and columns, so they can run before the code. Canary with a few
accounts, then widen while watching verified successes, invalid-response rate, oldest waiting job and write
errors.

**Rollback** if invalid responses rise above a set threshold, the oldest waiting job keeps growing, or write
errors appear. Rolling back must **not** bring back the handler that writes zeros: the old code path is not
deployable (`BrokenRefreshHandler` refuses to run in production), so rollback means pausing refreshes, not
restoring the old handler.

**Repair.** Run `php artisan refresh:repair-zeros` to make every profile whose stored `0` was never
accepted by the validating writer due now; the next validated response repairs it (and legitimate zeros are
left alone). Confirm with `--dry-run` first.

**Recovery is verified** when verified successes match declared ones, the oldest waiting job age goes down,
attempts per success return to normal and a sample of stored profiles matches the upstream.

## Limits and unfinished work

- **Direct OnlyFans retrieval stops at the request signature by choice** (see the section above): the source
  and parser are complete and tested, but a real 200 needs a `sign` header this project will not forge, so
  the only live end-to-end evidence is through FansAPI.
- Only SQLite on one machine; PostgreSQL is proposed but not tested.
- The derived FansAPI revision depends on clocks; `favoritedCount` vs. `reactedCount` is unresolved; a live
  cache miss was not observed.
- Paused jobs are released and re-fetched from Redis until the pause ends (bounded admission is the next step).
- Account pause bookkeeping in `AccountGate` uses several Redis commands, not one atomic script; two
  simultaneous 429s could both count a strike.
- With PostgreSQL, the follow-up reads that label an outcome `unchanged` or `stale` could see a concurrent
  commit; the data stays correct, only the label could differ.
- Memory was not measured under the workload; the crash test covers only a worker killed between commit and ack.
- The web page and the two JSON routes have no authentication.

**Time spent:** about 2 h 40 min on the original submission (2026-12-23, 13:28–14:16 and 15:45–17:37; a
lunch break excluded), plus about 1 h 30 min on the 2026-12-24 resubmission (direct OnlyFans source,
identity validation, corrupted-zero repair), including setup and the final reviews.
