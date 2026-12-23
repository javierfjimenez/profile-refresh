<?php

namespace Tests\Feature\Http;

use App\Models\Account;
use App\Models\Profile;
use App\Profiles\RefreshScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Mockery;
use Tests\TestCase;

class HomePageTest extends TestCase
{
    use RefreshDatabase;

    private function profile(string $username, ?string $name, int $likes): Profile
    {
        return Profile::create([
            'account_id' => Account::firstOrCreate(['name' => 'fansapi'])->id, 'username' => $username,
            'source' => 'fansapi', 'name' => $name, 'likes' => $likes,
        ]);
    }

    public function test_empty_state_explains_how_to_start(): void
    {
        $this->get('/')->assertOk()->assertSee('No profiles yet')->assertSee('profile:fetch madison420ivy');
    }

    public function test_lists_profiles_by_likes_with_last_refresh_status(): void
    {
        $this->profile('small', null, 10);
        app(RefreshScheduler::class)->request($this->profile('madison420ivy', 'Madison Ivy', 617505));

        $this->get('/')
            ->assertOk()
            ->assertSee('2 tracked profiles')
            ->assertSeeInOrder(['madison420ivy', 'Madison Ivy', '617,505', 'pending', 'small'])
            ->assertSee('/api/profiles/madison420ivy', false);
    }

    public function test_search_uses_scout(): void
    {
        $this->profile('madison420ivy', 'Madison Ivy', 617505);
        $this->profile('someone', 'Other Person', 5);

        $this->get('/?q=madison')->assertOk()->assertSee('madison420ivy')->assertDontSee('someone');
        $this->get('/?q=ivy')->assertOk()->assertSee('madison420ivy');
        $this->get('/?q=zzz')->assertOk()->assertSee('No profiles match');
    }

    public function test_output_is_escaped(): void
    {
        $this->profile('x', '<script>alert(1)</script>', 1);

        $this->get('/')->assertOk()->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_warns_when_horizon_is_not_running(): void
    {
        $this->horizon([]);
        $this->get('/')->assertOk()->assertSee('Horizon is not running');

        $this->horizon([(object) ['name' => 'master']]);
        $this->get('/')->assertOk()->assertDontSee('Horizon is not running');
    }

    public function test_the_page_still_loads_when_redis_is_down(): void
    {
        $this->app->instance(MasterSupervisorRepository::class, Mockery::mock(MasterSupervisorRepository::class)
            ->shouldReceive('all')->andThrow(new \RedisException('Connection refused'))->getMock());

        $this->get('/')->assertOk()->assertSee('Horizon is not running');
    }

    private function horizon(array $supervisors): void
    {
        $this->app->instance(MasterSupervisorRepository::class, Mockery::mock(MasterSupervisorRepository::class, ['all' => $supervisors]));
    }
}
