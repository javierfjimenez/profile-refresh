# AI use

## Tools

- **Claude (chat)** helped analyse the task and write the work plan used for this project.
- **Claude Code (Claude Opus)** wrote the code, tests, scripts and documentation, and ran the commands
  (tests, workloads, the crash test, the live calls after the first one). It worked phase by phase and
  stopped after each phase for review. A Claude Code subagent read the public FansAPI docs
  (`docs/fansapi-api.md`).
- Commits are under my name, without an AI co-author line; this file is the declaration of AI use.

## On the direct-OnlyFans requirement (resubmission)

The reviewers asked for direct, browser-free retrieval from OnlyFans. Claude Code built the
`OnlyFansSource` and parser path and recorded real requests, but declined to reverse-engineer and forge
OnlyFans' `sign` header (its anti-bot request signing). That boundary was the assistant's; I agree with it,
and I decided how to present it to the reviewers. The integration is complete and tested up to that point;
the signature is a deliberate, documented gap.

## What I checked myself

- Ran the first live call (`php artisan profile:fetch madison420ivy`) in my own terminal and confirmed
  the HTTP 200 and the fields.
- Opened https://onlyfans.com/madison420ivy and compared it with the API response: 617.5K likes =
  `favoritedCount` 617505; photos, videos, posts, media and streams match too.
- Reviewed each phase's summary, commands and outputs before approving the next phase, read the code
  and ran commands myself.
- Obtained the FansAPI key and kept it only in `.env`.

## Incorrect suggestions caught

Details in [`docs/ai-notes.md`](docs/ai-notes.md).

In the plan:
- It assumed Redis was installed; it was not (added `compose.yaml`).
- It proposed `insertOrIgnore`, which in SQLite also hides NOT NULL and foreign key errors. Replaced with
  `ON CONFLICT (column) DO NOTHING`.
- It proposed a cap on `attempts()` for crashing jobs, but releases increment it too. Crashed deliveries are
  counted separately.
- It used `retryUntil()` as if evaluated at run time; it is computed at dispatch, so the deadline is passed
  into the job.
- `block(0)` on the account funnel made the healthy account's jobs bounce against their own limit (18.2 s for
  20 jobs). Measured in the workload and fixed (`block(1)`, Horizon `sleep: 1`).

In the generated code (all caught by tests or runs before commit):
- A rewrite of `config/horizon.php` cut an array in half and the app stopped booting.
- `Carbon::parse('')` returns "now", so a cached FansAPI response without `cached_at` would have become the
  newest revision. Validated before parsing, with a test.
- The first `profile:fetch --queue` relied on `wasRecentlyCreated`, which `find()` never sets; it would never
  have dispatched.
- A concurrency test asserted something that depends on luck (both processes winning a write). Replaced with
  an overlap check on the two write windows.
- Test-only mistakes: a helper named `run()` clashed with PHPUnit, re-faking `Http` kept the first stub, and
  `$model->update()` on a stale model wrote nothing.
- A shell variable that zsh did not split put three commits into one (undone locally before any push), and a
  script left the PHP built-in server's worker processes running.

## Not verified

- A live OnlyFans 200: the direct API returns 400 without a forged signature, which was not built. The
  `onlyfans` parse path is verified only against a real-shape fixture, not a live response.
- A live FansAPI cache miss (`is_cached: false`); only cache hits were observed.
- Whether `favoritedCount` or `reactedCount` is the intended "likes" field; both had the same value.
- FansAPI's real 429 and 401/402/403 responses; they are simulated.
- PostgreSQL, multiple machines, Redis failover and any load beyond 60 jobs on one laptop.
- Memory under the workload; the crash test covers only a worker killed between commit and ack.
