<!-- Generated from real runs: tools/run-workload.sh 3 (demo:workload + demo:report), 2026-12-23. Raw results in 06-runs/. -->

# Before / after: two-account workload

## Summary

| | before (broken handler, no retries) | after (the fix) |
|---|---|---|
| Declared successes | 60 / 60 in every run | 60 / 60 in every run |
| **Verified updates** | **0 / 60** in every run | **60 / 60** in every run |
| Profiles left at 0 likes | 60 (all of them) | 0 |
| Account a: upstream calls / 429s | 40 / 40 | 43–46 / 3–6 |
| Account a: attempts per verified update | n/a (none verified) | 1.08–1.15 |
| Account b: attempts per verified update | n/a | 1.00 |
| Account a: oldest waiting job, max | 1.7–1.9 s | 15.1–21.2 s |
| Account b: oldest waiting job, max | 2.7–2.9 s | 2.1–4.2 s |
| Account b: last refresh finished | 1.1–2.3 s | 1.8–3.8 s |

How to read it:

- **"before" empties its queue faster and reports more speed, and every refresh it reports is wrong.**
  It does not retry, so 40 jobs of account a finish in about 1 s, each one writing 0 likes after a 429,
  and account b's jobs write 0 because likes moved into `profile`. 60 declared successes, 0 verified.
  A completed job proves nothing; that is the incident.
- **"after" waits out account a's rate limit instead of hammering it.** a's oldest job grows to 15–21 s
  because the account is paused for the 10 s window plus backoff; a single probe reopens it and the rest
  finish within a few seconds. 3–6 calls get a 429 instead of 40.
- **Account b keeps working while a is paused**: all 20 of b's refreshes finish in 1.8–3.8 s with one call
  each, while a is still paused (timeline below).
- Small local workload on one machine with a fake upstream; it says nothing about 50 million jobs a day.

## Account b progresses while a is paused (refresh.log, after #2)

Events per second since the workload started, from `storage/logs/refresh.log` filtered by this run's refresh ids.

| t (s) | a: 429 received | a: released without calling (paused / probe in flight) | a: finished | b: finished | note |
|---:|---:|---:|---:|---:|---|
| 0 | 1 | 39 |  | 8 |  |
| 1 | 1 | 12 |  | 10 |  |
| 2 |  | 14 |  | 2 |  |
| 3 |  | 13 |  |  |  |
| 5 | 1 | 13 |  |  |  |
| 6 |  | 21 |  |  |  |
| 7 |  | 18 |  |  |  |
| 11 |  | 6 |  |  |  |
| 12 |  | 18 | 1 |  | probe succeeded, account a reopened |
| 13 |  |  | 14 |  |  |
| 14 |  |  | 16 |  |  |
| 15 |  |  | 7 |  |  |
| 16 |  |  | 1 |  |  |
| 17 |  |  | 1 |  |  |

All 20 of b's refreshes are done in the first 3 s. Meanwhile a's jobs are released without calling the
upstream (the "released without calling" column) until the pause ends; at t=12 s one probe succeeds,
the account reopens and a's 40 refreshes finish by t=17 s.

## First attempt: what the workload exposed

The first "after" run (`06-runs/first-attempt-after-block0-sleep3.json`) used `Redis::funnel(...)->block(0)`
and Horizon's default worker `sleep` of 3 s. Account b took **18.2 s** to finish 20 jobs of 100 ms, and its
oldest job reached 18.8 s, even though b never received a 429.

`refresh.log` showed why: b's 20 jobs were released **60 times** with reason `account_concurrency_full`.
With 4 workers and 2 slots per account, b's own jobs found b's funnel full, bounced for 1–2 s, and when the
queue was empty the workers slept 3 s before picking them up again. b was waiting on its own limit, not on a.

Fix: wait up to 1 s for a slot (`block(1)`; a healthy account frees one within its latency, and a paused
account never reaches the funnel) and Horizon `sleep: 1`. b now finishes in 1.8–3.8 s. Nothing else changed.

## Full report (demo:report)

Setup: account a = 40 jobs, 429 without Retry-After for 10 s then 200; account b = 20 jobs, always 200.
Fake upstream latency 100 ms. Horizon: 4 processes, one queue. Account a jobs queued first.
Every profile starts at 120000 likes / revision 1. Machine: Darwin 27.2.0 arm64, PHP 8.5.13.
"Verified" = stored likes and revision equal the last valid response the fake upstream sent for that profile.

### Account a

| metric | before #1 | before #2 | before #3 | after #1 | after #2 | after #3 |
|---|---:|---:|---:|---:|---:|---:|
| declared successes | 40 | 40 | 40 | 40 | 40 | 40 |
| verified updates | 0 | 0 | 0 | 40 | 40 | 40 |
| profiles left at 0 likes | 40 | 40 | 40 | 0 | 0 | 0 |
| upstream calls | 40 | 40 | 40 | 46 | 43 | 45 |
| of which 429 | 40 | 40 | 40 | 6 | 3 | 5 |
| attempts per verified update | n/a | n/a | n/a | 1.15 | 1.08 | 1.13 |
| oldest waiting job, max (s) | 1.9 | 1.8 | 1.7 | 21.2 | 17.2 | 15.1 |
| last refresh finished (s) | 1.1 | 1.2 | 1.3 | 20.8 | 16.8 | 14.9 |
| refreshes failed | 0 | 0 | 0 | 0 | 0 | 0 |
| still pending at end | 0 | 0 | 0 | 0 | 0 | 0 |

### Account b

| metric | before #1 | before #2 | before #3 | after #1 | after #2 | after #3 |
|---|---:|---:|---:|---:|---:|---:|
| declared successes | 20 | 20 | 20 | 20 | 20 | 20 |
| verified updates | 0 | 0 | 0 | 20 | 20 | 20 |
| profiles left at 0 likes | 20 | 20 | 20 | 0 | 0 | 0 |
| upstream calls | 20 | 20 | 20 | 20 | 20 | 20 |
| of which 429 | 0 | 0 | 0 | 0 | 0 | 0 |
| attempts per verified update | n/a | n/a | n/a | 1 | 1 | 1 |
| oldest waiting job, max (s) | 2.9 | 2.8 | 2.7 | 4.2 | 2.2 | 2.1 |
| last refresh finished (s) | 1.1 | 2.2 | 2.3 | 3.8 | 1.8 | 1.9 |
| refreshes failed | 0 | 0 | 0 | 0 | 0 | 0 |
| still pending at end | 0 | 0 | 0 | 0 | 0 | 0 |

### Queue over time: before #1 (pending refreshes and oldest waiting age in s, sampled every second)

| t (s) | a pending | a oldest | b pending | b oldest |
|---:|---:|---:|---:|---:|
| 1 | 20 | 1.9 | 20 | 1.9 |
| 2 | 0 | 0 | 8 | 2.9 |
| 3 | 0 | 0 | 0 | 0 |

### Queue over time: after #1 (pending refreshes and oldest waiting age in s, sampled every second)

| t (s) | a pending | a oldest | b pending | b oldest |
|---:|---:|---:|---:|---:|
| 1 | 40 | 1.2 | 20 | 1.2 |
| 2 | 40 | 2.2 | 4 | 2.2 |
| 3 | 40 | 3.2 | 2 | 3.2 |
| 4 | 40 | 4.2 | 1 | 4.2 |
| 5 | 40 | 5.2 | 0 | 0 |
| 6 | 40 | 6.2 | 0 | 0 |
| 7 | 40 | 7.2 | 0 | 0 |
| 8 | 40 | 8.2 | 0 | 0 |
| 9 | 40 | 9.2 | 0 | 0 |
| 10 | 40 | 10.2 | 0 | 0 |
| 11 | 40 | 11.2 | 0 | 0 |
| 12 | 40 | 12.2 | 0 | 0 |
| 13 | 40 | 13.2 | 0 | 0 |
| 14 | 40 | 14.2 | 0 | 0 |
| 15 | 40 | 15.2 | 0 | 0 |
| 16 | 40 | 16.2 | 0 | 0 |
| 17 | 38 | 17.2 | 0 | 0 |
| 18 | 28 | 18.2 | 0 | 0 |
| 19 | 12 | 19.2 | 0 | 0 |
| 20 | 3 | 20.2 | 0 | 0 |
| 21 | 1 | 21.2 | 0 | 0 |
| 22 | 0 | 0 | 0 | 0 |
