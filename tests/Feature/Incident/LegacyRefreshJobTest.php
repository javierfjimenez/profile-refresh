<?php

namespace Tests\Feature\Incident;

use App\Legacy\LegacyRefreshJob;
use App\Models\Account;
use App\Models\Profile;
use App\Models\Refresh;
use App\Profiles\RefreshScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LegacyRefreshJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_reproduces_the_incident_in_the_workload(): void
    {
        Http::preventStrayRequests();
        Http::fake(['exercise.test/profiles/a-001' => Http::response(['error' => 'Too Many Requests'], 429)]);
        $profile = Profile::create([
            'account_id' => Account::create(['name' => 'a'])->id, 'username' => 'a-001', 'source' => 'exercise',
            'likes' => 120000, 'revision' => 1,
        ]);
        $refresh = app(RefreshScheduler::class)->request($profile);

        app()->call([(new LegacyRefreshJob($refresh->id))->withFakeQueueInteractions(), 'handle']);

        $this->assertSame(0, $profile->fresh()->likes, 'the 429 wrote 0 likes');
        $this->assertSame(Refresh::SUCCEEDED, $refresh->fresh()->status, 'and was declared a success');
    }
}
