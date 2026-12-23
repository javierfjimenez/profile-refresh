<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>profile-refresh</title>
    <style>
        :root {
            --bg: #f6f7f9; --card: #fff; --ink: #1d2330; --muted: #6b7385; --line: #e3e6ec;
            --accent: #2f6fed; --ok: #1f8a4c; --warn: #b7791f; --bad: #c53030;
        }
        * { box-sizing: border-box; }
        body { margin: 0; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; background: var(--bg); color: var(--ink); }
        main { max-width: 1080px; margin: 0 auto; padding: 32px 20px 64px; }
        header { display: flex; flex-wrap: wrap; align-items: end; justify-content: space-between; gap: 16px; margin-bottom: 20px; }
        h1 { margin: 0; font-size: 24px; }
        .sub { margin: 4px 0 0; color: var(--muted); }
        form.search { display: flex; gap: 8px; align-items: center; }
        input[type=search] { width: 260px; padding: 8px 12px; border: 1px solid var(--line); border-radius: 8px; font: inherit; }
        button { padding: 8px 14px; border: 1px solid var(--accent); border-radius: 8px; background: var(--accent); color: #fff; font: inherit; cursor: pointer; }
        button.ghost { background: transparent; color: var(--accent); padding: 4px 12px; }
        button:disabled { opacity: .5; cursor: default; }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 12px; overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 10px 14px; text-align: left; border-bottom: 1px solid var(--line); white-space: nowrap; }
        th { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); font-weight: 600; }
        tr:last-child td { border-bottom: 0; }
        .num { text-align: right; font-variant-numeric: tabular-nums; }
        .name, .muted { color: var(--muted); }
        .name { font-size: 13px; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 12px; font-weight: 600; background: #eef0f4; color: var(--muted); }
        .badge.succeeded { background: #e3f4ea; color: var(--ok); }
        .badge.pending { background: #fdf3e1; color: var(--warn); }
        .badge.failed, .badge.expired { background: #fbe7e7; color: var(--bad); }
        .fail { color: var(--bad); font-size: 12px; }
        .progress { color: var(--warn); font-size: 12px; }
        a { color: var(--accent); text-decoration: none; }
        a:hover { text-decoration: underline; }
        .notice { margin-bottom: 16px; padding: 10px 14px; border: 1px solid #f1d9a7; border-radius: 10px; background: #fdf6e7; color: #7a5410; }
        .empty { padding: 40px 20px; text-align: center; color: var(--muted); }
        code { background: #eef0f4; padding: 1px 6px; border-radius: 4px; font-size: 13px; }
        .pager { display: flex; justify-content: space-between; margin-top: 12px; color: var(--muted); font-size: 13px; }
        aside { margin-top: 28px; color: var(--muted); font-size: 13px; }
        aside p { margin: 4px 0; }
    </style>
</head>
<body>
<main>
    <header>
        <div>
            <h1>profile-refresh</h1>
            <p class="sub">{{ $total }} tracked {{ \Illuminate\Support\Str::plural('profile', $total) }} · refreshed by Horizon workers</p>
        </div>
        <form class="search" method="get" action="{{ route('home') }}">
            <input type="search" name="q" value="{{ $q }}" placeholder="Search username or name" aria-label="Search">
            <button type="submit">Search</button>
            @if ($q !== '')<a href="{{ route('home') }}">Clear</a>@endif
        </form>
    </header>

    @unless ($horizonRunning)
        <div class="notice">Horizon is not running, so refreshes will stay <strong>pending</strong>. Start it with <code>php artisan horizon</code>.</div>
    @endunless

    <div class="card">
        @if ($profiles->isEmpty())
            <div class="empty">
                @if ($q !== '')
                    No profiles match “{{ $q }}”.
                @else
                    No profiles yet. Run <code>php artisan profile:fetch madison420ivy --queue --wait=30</code>.
                @endif
            </div>
        @else
            <table>
                <thead>
                <tr>
                    <th>Profile</th><th>Account</th><th class="num">Likes</th><th>Last success</th>
                    <th>Next refresh</th><th>Last refresh</th><th></th>
                </tr>
                </thead>
                <tbody>
                @foreach ($profiles as $profile)
                    @php($refresh = $profile->latestRefresh)
                    <tr data-username="{{ $profile->username }}">
                        <td>
                            <a href="{{ route('profiles.show', $profile->username) }}">{{ $profile->username }}</a>
                            @if ($profile->name)<div class="name">{{ $profile->name }}</div>@endif
                        </td>
                        <td class="muted">{{ $profile->account->name }}</td>
                        <td class="num likes">{{ $profile->likes === null ? '—' : number_format($profile->likes) }}</td>
                        <td class="success" title="{{ $profile->last_success_at }}">{{ $profile->last_success_at?->diffForHumans() ?? '—' }}</td>
                        <td class="next" title="{{ $profile->next_refresh_at }}">{{ $profile->next_refresh_at?->diffForHumans() ?? '—' }}</td>
                        <td class="status">
                            @if ($refresh)
                                <span class="badge {{ $refresh->status }}">{{ $refresh->status }}</span>
                                @if ($refresh->failure_code)<div class="fail">{{ $refresh->failure_code }}</div>@endif
                            @else
                                <span class="muted">—</span>
                            @endif
                        </td>
                        <td><button class="ghost" type="button" onclick="refreshProfile(this)">Refresh</button></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>

    @if ($profiles->hasPages())
        <div class="pager">
            <span>Page {{ $profiles->currentPage() }} of {{ $profiles->lastPage() }}</span>
            <span>
                @if ($profiles->previousPageUrl())<a href="{{ $profiles->previousPageUrl() }}">← Previous</a>@endif
                @if ($profiles->nextPageUrl())&nbsp; <a href="{{ $profiles->nextPageUrl() }}">Next →</a>@endif
            </span>
        </div>
    @endif

    <aside>
        <p>JSON: <code>GET /api/profiles/{username}</code> · <code>POST /api/profiles/{username}/refresh</code> (tracked profiles only, 10 per minute).</p>
        <p>Refreshes need Horizon running (<code>php artisan horizon</code>). Logs: <code>storage/logs/refresh.log</code>.</p>
        <p>Exercise profiles (<code>a-</code>, <code>b-</code>, <code>c-</code>, <code>demo-</code>) need the fake upstream: <code>PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8099 tools/fake-upstream.php</code>. Without it they fail after retries and keep their likes.</p>
    </aside>
</main>

<script>
    // Same wording as Carbon's diffForHumans(): "5 minutes ago", "23 hours from now".
    function relative(iso) {
        if (!iso) return '—';
        let n = Math.round((new Date(iso) - Date.now()) / 1000);
        const suffix = n < 0 ? 'ago' : 'from now';
        n = Math.abs(n);
        for (const [unit, size] of [['day', 86400], ['hour', 3600], ['minute', 60], ['second', 1]]) {
            if (n >= size || unit === 'second') {
                const v = Math.max(1, Math.floor(n / size));
                return `${v} ${unit}${v === 1 ? '' : 's'} ${suffix}`;
            }
        }
    }

    // POST the refresh, then poll until it leaves "pending". Retries with backoff can take minutes.
    async function refreshProfile(button) {
        const row = button.closest('tr');
        const user = encodeURIComponent(row.dataset.username);
        const cell = row.querySelector('.status');
        const json = { headers: { Accept: 'application/json' } };
        const show = (status, detail) => {
            cell.replaceChildren();
            cell.append(Object.assign(document.createElement('span'), { className: `badge ${status}`, textContent: status }));
            if (detail) cell.append(Object.assign(document.createElement('div'), { className: status === 'pending' ? 'progress' : 'fail', textContent: detail }));
        };
        const progress = refresh => {
            const last = refresh.attempts.at(-1);
            return refresh.upstream_attempts === 0 ? 'queued' : `retrying · ${refresh.upstream_attempts} ${refresh.upstream_attempts === 1 ? 'call' : 'calls'} · last: ${last?.outcome ?? '?'}`;
        };
        const fill = profile => {
            row.querySelector('.likes').textContent = profile.likes === null ? '—' : profile.likes.toLocaleString('en-US');
            for (const [cls, iso] of [['.success', profile.last_success_at], ['.next', profile.next_refresh_at]]) {
                Object.assign(row.querySelector(cls), { textContent: relative(iso), title: iso ?? '' });
            }
        };

        button.disabled = true;
        try {
            const res = await fetch(`/api/profiles/${user}/refresh`, { method: 'POST', ...json });
            if (!res.ok) return show('failed', res.status === 429 ? 'too many requests' : `HTTP ${res.status}`);
            show('pending', 'queued');

            for (const started = Date.now(); Date.now() - started < 5 * 60 * 1000;) {
                await new Promise(r => setTimeout(r, Math.min(5000, 1000 + (Date.now() - started) / 10)));
                const { data } = await (await fetch(`/api/profiles/${user}`, json)).json();
                const refresh = data.last_refresh;
                if (refresh.status === 'pending') {
                    show('pending', progress(refresh));
                    continue;
                }
                show(refresh.status, refresh.failure_code);
                return fill(data);
            }
            show('pending', 'still queued after 5 min: is Horizon running? reload later');
        } catch {
            show('failed', 'network error');
        } finally {
            button.disabled = false;
        }
    }
</script>
</body>
</html>
