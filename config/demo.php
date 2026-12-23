<?php

// Shared with tools/fake-upstream.php (FAKE_UPSTREAM_STATE / FAKE_UPSTREAM_LOG).
return [
    'fake_upstream_state' => env('FAKE_UPSTREAM_STATE', storage_path('app/fake-upstream.json')),
    'fake_upstream_log' => env('FAKE_UPSTREAM_LOG', storage_path('app/fake-upstream.log')),
    'results_path' => storage_path('app/workload'),
];
