<?php

namespace Tests\Feature\Incident;

use App\Models\Account;
use App\Models\Profile;
use App\Profiles\RefreshScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RepairZerosCommandTest extends TestCase
{
    use RefreshDatabase;

    private function profile(string $username, int $likes, int $revision, ?int $validatedLikes, ?int $validatedRevision): Profile
    {
        return Profile::create([
            'account_id' => Account::firstOrCreate(['name' => 'a'])->id, 'username' => $username, 'source' => 'exercise',
            'likes' => $likes, 'revision' => $revision,
            'validated_likes' => $validatedLikes, 'validated_revision' => $validatedRevision,
            'next_refresh_at' => now()->addDays(3),
        ]);
    }

    public function test_only_unproven_zeros_become_due(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 10:00:00'));
        $corrupted = $this->profile('a-1', 0, 11, 120000, 10);
        $legacy = $this->profile('a-2', 0, 5, null, null);
        $legitimate = $this->profile('a-3', 0, 7, 0, 7);
        $nonZero = $this->profile('a-4', 5000, 9, null, null);
        $pending = $this->profile('a-5', 0, 3, null, null);
        app(RefreshScheduler::class)->request($pending);

        $this->artisan('refresh:repair-zeros --dry-run')->expectsOutput('would schedule 2 unproven zero-like profiles')->assertSuccessful();
        $this->assertTrue($corrupted->fresh()->next_refresh_at->isFuture(), 'dry run changes nothing');

        $this->artisan('refresh:repair-zeros')->expectsOutput('scheduled 2 unproven zero-like profiles')->assertSuccessful();

        foreach ([$corrupted, $legacy] as $p) {
            $this->assertTrue($p->fresh()->next_refresh_at->equalTo(now()), "{$p->username} due now");
        }
        foreach ([$legitimate, $nonZero, $pending] as $p) {
            $this->assertTrue($p->fresh()->next_refresh_at->isFuture(), "{$p->username} untouched");
        }
    }
}
