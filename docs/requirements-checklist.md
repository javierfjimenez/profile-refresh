# Requirements checklist

Each requirement from the [task statement](https://fansapi.notion.site/test-task-for-engineer-onyfansapi)
and the 2026-12-24 resubmission feedback, where it is met and the evidence.
✅ done · ⚠️ partial or documented limit · 🚫 declined on principle · ⏳ done at submission.

## Resubmission feedback (2026-12-24)

| | Requirement | Where | Evidence |
|---|---|---|---|
| ⚠️🚫 | Direct browser-free retrieval from OnlyFans (no FansAPI, no headless browser) | `OnlyFansSource` + parser `onlyfans` shape, wired end to end | `OnlyFansSourceTest`; [09-onlyfans-direct.txt](evidence/09-onlyfans-direct.txt) — source complete and tested, but the live API needs a forged `sign` header (anti-bot), which is **not** built |
| ✅ | Strict upstream id and username identity validation vs the stored record | `ProfileParser::identity` + `ProfileWriter` identity check; `(source, upstream_id)` unique | `IdentityValidationTest`, `FansApiParserTest` |
| ✅ | Safe same-revision corrupted-zero repair that keeps legitimate zeros, no stuck scheduling | `validated_likes`/`validated_revision`; `repaired` outcome; conflicts postpone `next_refresh_at`; `refresh:repair-zeros` | `CorruptedZeroRepairTest`, `RepairZerosCommandTest` |
| ✅ | Passing regression tests; post-commit replay with zero extra upstream requests | 206 tests; replay of repair and identity rejection | [08-final-test-run.txt](evidence/08-final-test-run.txt), `ReplayAfterWriteTest` |

## Setup and scope

| | Requirement | Where | Evidence |
|---|---|---|---|
| ✅ | Laravel 13 | `composer.lock` (laravel/framework 13.49.0) | `php artisan --version` |
| ✅ | Laravel Scout for search | `Profile` is `Searchable`; `profile:search`, search box on `/` | [05-live-queued.txt](evidence/05-live-queued.txt) |
| ✅ | Redis | `compose.yaml`; queue, cache, account gate | [04-horizon-end-to-end.txt](evidence/04-horizon-end-to-end.txt) |
| ✅ | Horizon | `config/horizon.php`, 4 fixed processes | [04-horizon-end-to-end.txt](evidence/04-horizon-end-to-end.txt) |
| ✅ | "UI can be very basic" | `/`: profiles, Scout search, Refresh button; `GET /api/profiles/{username}`, `POST /api/profiles/{username}/refresh` | `tests/Feature/Http/` |
| ✅ | Profiles, refresh jobs, repeatable workload trigger, logs to follow it | `profiles`, `RefreshProfileJob`, `demo:workload`, `storage/logs/refresh.log` | [06-before-after.md](evidence/06-before-after.md) |

## TL;DR

| | Requirement | Where | Evidence |
|---|---|---|---|
| ✅ | Full profile information for onlyfans.com/madison420ivy | `FansApiSource`, 89 fields stored | [01-live-fetch.txt](evidence/01-live-fetch.txt), [05-live-queued.txt](evidence/05-live-queued.txt) |
| ✅ | Without burning too much RAM | one HTTP request, no browser; 30 MB heap / 65 MB RSS | [01-live-fetch.txt](evidence/01-live-fetch.txt) |
| ✅ | Scalable with background queue workers (Horizon) | `profile:fetch --queue` | [05-live-queued.txt](evidence/05-live-queued.txt) |

## The incident

| | Requirement | Where | Evidence |
|---|---|---|---|
| ✅ | Broken handler: top-level `likes`, missing → 0, every response a success | `app/Legacy/BrokenRefreshHandler.php` | [02-broken-handler.txt](evidence/02-broken-handler.txt) |
| ✅ | Last valid 120,000; old format `likes: 120000, revision: 10`; new format `profile.likes: 121000, revision: 11` | `tests/Fixtures/incident/` | [02-broken-handler.txt](evidence/02-broken-handler.txt) |
| ✅ | 429 without Retry-After, retried on a randomized delay | `FailurePolicy`, `Backoff` (equal jitter) | `BackoffTest`, `FailurePolicyTest` |
| ✅ | HTTP 500 with an empty body | fixture `server-error-empty.json` | [02-broken-handler.txt](evidence/02-broken-handler.txt) |
| ✅ | Record what the broken handler does | `incident:broken-handler` | [02-broken-handler.txt](evidence/02-broken-handler.txt) |
| ✅ | Failing test before the fix | commit `Add failing regression tests` precedes the fix; 17/19 fail | [03-failing-tests.txt](evidence/03-failing-tests.txt) |
| ✅ | A completed job is not proof of a refresh | "verified updates" compare stored values with what was sent | [06-before-after.md](evidence/06-before-after.md) |

## 1. Protect the data

| | Requirement | Where | Evidence |
|---|---|---|---|
| ✅ | Accept both response formats | `ProfileParser` | `ProfileParserTest`, `RefreshRegressionTest` |
| ✅ | Validate before changing stored data | parser is pure; writer only receives a parsed result | `RefreshRegressionTest` |
| ✅ | Failed or malformed response keeps the last valid profile, not a success | `ProfileWriter::writeFailure` | `RefreshRegressionTest` (429, 500, non-JSON, invalid bodies) |
| ✅ | Missing likes invalid; explicit 0 valid; negative / non-numeric rejected | `ProfileParser` | `ProfileParserTest` (20 invalid cases) |
| ✅ | Duplicate or concurrent jobs do not create duplicate profiles | unique `username`, `ON CONFLICT DO NOTHING` | `RefreshSchedulerTest`, `ReplayAfterWriteTest` |
| ✅ | An older revision arriving last does not overwrite newer data | conditional `UPDATE ... revision < ?` | `RefreshRegressionTest`, two-process race in [04-passing-tests.txt](evidence/04-passing-tests.txt) |
| ✅ | Last attempt, last success and failure details distinguishable | `last_attempt_at`, `last_success_at`, `last_failure_*`, `refresh_attempts` | `ProfileWriterTest`, `profile:show` |
| ✅ | > 100,000 likes every 24 h, others 72 h, exactly 100,000 → 72 h | `RefreshScheduler::intervalHours` | `RefreshSchedulerTest` |
| ✅ | Do not re-schedule work that is already pending | unique `refreshes.active_key`; `requestDue` skips pending | `RefreshSchedulerTest` |
| ✅ | Focused tests (format bug, failed requests, duplicate execution, older response last), run, results included | `tests/` | [08-final-test-run.txt](evidence/08-final-test-run.txt) (206 tests) |

## 2. Keep the queue moving

| | Requirement | Where | Evidence |
|---|---|---|---|
| ✅ | Rate limits, timeouts, temporary server errors and permanent failures handled differently, with a retry limit | `FailurePolicy` (8 / 5 / 2 / 1 calls) | `FailurePolicyTest`, `RefreshProfileJobTest` |
| ✅ | Explain worker timeout, job timeout and Redis `retry_after` | README, Queue | `TimeoutOrderTest` |
| ✅ | Avoid two workers on the same long-running attempt | `WithoutOverlapping` (45 s) + conditional UPDATE | README; [07-worker-crash.txt](evidence/07-worker-crash.txt) |
| ✅ | Repeatable workload, two accounts: one rate-limited burst, one valid; small counts recorded | `demo:workload`, `tools/run-workload.sh` (40 + 20 jobs, 10 s, 100 ms, 4 workers) | [06-before-after.md](evidence/06-before-after.md) |
| ✅ | Failing account cannot consume all capacity | `AccountGate`: funnel 2 slots, pause, single probe | [06-before-after.md](evidence/06-before-after.md) |
| ✅ | Other account keeps refreshing; recovery when the limit clears | per-second log timeline | [06-before-after.md](evidence/06-before-after.md) |
| ✅ | Replay a job after its database write | `ReplayAfterWriteTest`; real SIGKILL | [07-worker-crash.txt](evidence/07-worker-crash.txt) |
| ✅ | What the local test proves and does not prove about a crash | README, Worker crash | [07-worker-crash.txt](evidence/07-worker-crash.txt) |
| ✅ | Logs follow account, profile, job and attempt; no secrets | `RefreshLog` (whitelisted fields) | [04-horizon-end-to-end.txt](evidence/04-horizon-end-to-end.txt) |
| ✅ | Before/after: successful refreshes, attempts per success, oldest waiting job; stored data checked | `demo:report` | [06-before-after.md](evidence/06-before-after.md) |

## 3. Explain the next scaling limit

| | Requirement | Where | Evidence |
|---|---|---|---|
| ✅ | 50M jobs/day: what to measure (peak arrivals, duration, concurrency, retry amplification, DB and Redis pressure, upstream limits, largest accounts) | README, Scaling | assumptions marked |
| ✅ | Likely bottleneck, evidence to collect, first change | README, Scaling | — |

## What to submit

| | Requirement | Where |
|---|---|---|
| ✅ | Source, dependency lockfiles, setup instructions, local response fixtures, regression tests | repository; `composer.lock`; README; `tests/Fixtures/` |
| ✅ | README: failure, evidence, fix, before/after, remaining limits, time spent | `README.md` |
| ✅ | Production plan: first 15 minutes, rollout, rollback, verify recovery | README, Production plan |
| ✅ | `AI.md`: tools, what was checked, incorrect suggestions caught, not verified | `AI.md` |
| ⏳ | `Firstname_Lastname.zip` and an email with a download link to join@fansapi.com | `Javier_Ferreira.zip` from `git archive`; the email is sent by Javier |
