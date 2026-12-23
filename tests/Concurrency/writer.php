<?php

/**
 * Helper process for ConcurrentWritesTest. Not a test itself.
 *
 *   php tests/Concurrency/writer.php setup
 *   php tests/Concurrency/writer.php write <safe|broken> <start_at_unix_float> <seed> <rev,rev,...>
 *   php tests/Concurrency/writer.php show
 *
 * The database file comes from DB_DATABASE, set by the parent test.
 */

use App\Legacy\BrokenRefreshHandler;
use App\Models\Account;
use App\Models\Profile;
use App\Profiles\FetchResult;
use App\Profiles\SafeRefreshHandler;
use Illuminate\Support\Facades\Artisan;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$mode = $argv[1] ?? '';

if ($mode === 'setup') {
    Artisan::call('migrate:fresh', ['--force' => true]);
    $account = Account::create(['name' => 'account-a']);
    Profile::create([
        'account_id' => $account->id, 'username' => 'madison420ivy', 'source' => 'fixture',
        'likes' => 120000, 'revision' => 10, 'data' => ['likes' => 120000, 'revision' => 10],
    ]);
    echo json_encode(['journal_mode' => DB::select('pragma journal_mode')[0]->journal_mode]), "\n";
    exit(0);
}

if ($mode === 'write') {
    [, , $handlerName, $startAt, $seed, $csv] = $argv;
    $revisions = array_map('intval', explode(',', $csv));
    mt_srand((int) $seed);
    shuffle($revisions);

    $profile = Profile::where('username', 'madison420ivy')->sole();
    $safe = app(SafeRefreshHandler::class);
    $broken = new BrokenRefreshHandler;

    // Barrier: both processes start writing at the same instant.
    while (microtime(true) < (float) $startAt) {
        usleep(500);
    }

    $outcomes = [];
    $startedAt = microtime(true);
    foreach ($revisions as $revision) {
        $result = new FetchResult(200, json_encode(['likes' => $revision * 1000, 'revision' => $revision]), 0, 0);
        if ($handlerName === 'broken') {
            $broken->handle($profile->fresh(), $result);
            $outcome = 'written';
        } else {
            $outcome = $safe->apply($profile, $result)->value;
        }
        $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;
    }

    echo json_encode(['pid' => getmypid(), 'started_at' => $startedAt, 'finished_at' => microtime(true), 'outcomes' => $outcomes]), "\n";
    exit(0);
}

if ($mode === 'show') {
    $profile = Profile::where('username', 'madison420ivy')->sole();
    echo json_encode(['likes' => $profile->likes, 'revision' => $profile->revision, 'profiles' => Profile::count()]), "\n";
    exit(0);
}

fwrite(STDERR, "unknown mode\n");
exit(2);
