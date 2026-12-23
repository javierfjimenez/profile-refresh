# FansAPI: what the public docs say (read 2026-12-23)

Sources: https://docs.fansapi.com/api-reference/public-profiles/get-profile-details,
https://docs.fansapi.com/introduction/essentials/credits,
https://docs.fansapi.com/introduction/essentials/rate-limits,
https://docs.fansapi.com/introduction/essentials/response-structure,
https://fansapi.com/pricing. Checked against one live response on 2026-12-23 (`docs/evidence/01-live-fetch.txt`).

| Topic | Documented | Used here |
|---|---|---|
| Endpoint | `GET https://app.fansapi.com/api/profiles/{username}` | yes |
| Auth | `Authorization: Bearer <key>` | yes |
| Cache | Profile details cached 24 h; a cache hit costs 0 credits | default call |
| `fresh=true` | Always returns real-time data; extra cost not stated | `--fresh` only |
| Body | `{ "data": {...}, "_meta": { "_credits", "_cache", "_rate_limits" } }` | |
| Likes | Schema has both `favoritedCount` and `favoritesCount`; meaning not stated. Live: `favoritedCount=617505`, `reactedCount=617505`, `favoritesCount=17` | `favoritedCount`, confirmed against the public page (see below) |
| Revision | No revision or version field | derive one (phase 5) |
| `cached_at` | Shown only on a cache hit (`_meta._cache.cached_at`). Live: `2026-12-23T18:33:03+00:00`, `credits.used=0` | |
| Errors | `{ "error": "..." }` with the HTTP status | |
| 429 | Documented; **no `Retry-After` header documented** | |
| 402 | Insufficient credits; not charged | stop |
| 401 | Not documented | |
| Cost | 1 credit per uncached request, also for upstream 404 | |
| Rate limit | Free 60/min, Basic 1,000/min; cached hits count | |
| Free plan | 100 welcome credits | |

## Likes field: checked against the public page

Javier opened https://onlyfans.com/madison420ivy on 2026-12-23 (15:52 local)
and compared it with the cached API response from 18:33 UTC:

| Public page | API field |
|---|---|
| heart 617.5K | `favoritedCount` 617505 (also `reactedCount` 617505) |
| 723 photos, 209 videos | `photosCount` 723, `videosCount` 209 |
| 184 posts, 932 media | `postsCount` 184, `mediasCount` 932 |
| 40 streams | `finishedStreamsCount` 40 |

`favoritesCount` (17) is likes given. `favoritedCount` is used as likes
received. `reactedCount` has the same value on this profile; one profile
cannot tell them apart, so that remains an open question.
