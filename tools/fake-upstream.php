<?php

/**
 * Local exercise-format upstream. Router for the PHP built-in server:
 *   PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8099 tools/fake-upstream.php
 *
 * GET /profiles/{account}-{n}. Behaviour per account from FAKE_UPSTREAM_STATE
 * (default storage/app/fake-upstream.json), re-read on every request:
 *   {"latency_ms": 100, "accounts": {"a": {"mode": "rate_limited", "until": 1798060000}}}
 * Modes: ok | old_format | rate_limited (429 until "until", optional "retry_after")
 *        | server_error (500, empty body) | invalid (200 without likes) | slow ("slow_ms").
 * Every response is appended to FAKE_UPSTREAM_LOG as JSON lines.
 */

$root = dirname(__DIR__);
$statePath = getenv('FAKE_UPSTREAM_STATE') ?: "{$root}/storage/app/fake-upstream.json";
$logPath = getenv('FAKE_UPSTREAM_LOG') ?: "{$root}/storage/app/fake-upstream.log";

$state = is_file($statePath) ? (json_decode((string) file_get_contents($statePath), true) ?: []) : [];
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if (! preg_match('#^/profiles/(([a-z0-9]+)-[A-Za-z0-9_.-]+)$#', (string) $path, $m)) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo '{"error":"Not Found"}';

    return true;
}

[, $username, $account] = $m;
$config = $state['accounts'][$account] ?? ['mode' => 'ok'];
$mode = $config['mode'] ?? 'ok';

if ($mode === 'rate_limited' && time() >= (int) ($config['until'] ?? 0)) {
    $mode = 'ok';
}

usleep(1000 * (int) ($state['latency_ms'] ?? 0));
if ($mode === 'slow') {
    usleep(1000 * (int) ($config['slow_ms'] ?? 15000));
    $mode = 'ok';
}

// Deterministic likes and id per username; revision = observation time in ms.
$likes = 90000 + (crc32($username) % 40000);
$id = 1 + (crc32("id:{$username}") % 1000000000);
$revision = (int) floor(microtime(true) * 1000);

[$status, $body, $headers] = match ($mode) {
    'rate_limited' => [429, '{"error":"Too Many Requests"}', isset($config['retry_after']) ? ['Retry-After: '.(int) $config['retry_after']] : []],
    'server_error' => [500, '', []],
    'invalid' => [200, json_encode(['revision' => $revision]), []],
    'old_format' => [200, json_encode(['id' => $id, 'username' => $username, 'likes' => $likes, 'revision' => $revision]), []],
    default => [200, json_encode(['profile' => ['id' => $id, 'username' => $username, 'likes' => $likes], 'revision' => $revision]), []],
};

http_response_code($status);
header('Content-Type: application/json');
foreach ($headers as $header) {
    header($header);
}
echo $body;

file_put_contents($logPath, json_encode([
    'at' => microtime(true), 'account' => $account, 'username' => $username, 'status' => $status,
    'likes' => $status === 200 && $mode !== 'invalid' ? $likes : null,
    'revision' => $status === 200 ? $revision : null,
])."\n", FILE_APPEND | LOCK_EX);

return true;
