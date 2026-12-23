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
| Likes | Schema has both `favoritedCount` and `favoritesCount`; meaning not stated. Live: `favoritedCount=617505`, `reactedCount=617505`, `favoritesCount=17` | `favoritedCount`, **pending check against the public page** |
| Revision | No revision or version field | derive one (phase 5) |
| `cached_at` | Shown only on a cache hit (`_meta._cache.cached_at`). Live: `2026-12-23T18:33:03+00:00`, `credits.used=0` | |
| Errors | `{ "error": "..." }` with the HTTP status | |
| 429 | Documented; **no `Retry-After` header documented** | |
| 402 | Insufficient credits; not charged | stop |
| 401 | Not documented | |
| Cost | 1 credit per uncached request, also for upstream 404 | |
| Rate limit | Free 60/min, Basic 1,000/min; cached hits count | |
| Free plan | 100 welcome credits | |
