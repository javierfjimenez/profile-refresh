<?php

namespace App\Providers;

use App\Profiles\ExerciseHttpSource;
use App\Profiles\FansApiSource;
use App\Profiles\OnlyFansSource;
use App\Profiles\ProfileSource;
use App\Profiles\RefreshHandler;
use App\Profiles\SafeRefreshHandler;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ProfileSource::class, fn ($app) => new FansApiSource(
            $app->make(Http::class),
            (string) config('services.fansapi.base_url'),
            config('services.fansapi.key'),
        ));

        $this->app->bind(ExerciseHttpSource::class, fn ($app) => new ExerciseHttpSource(
            $app->make(Http::class),
            (string) config('services.exercise_upstream.base_url'),
        ));

        $this->app->bind(OnlyFansSource::class, fn ($app) => new OnlyFansSource(
            $app->make(Http::class),
            (string) config('services.onlyfans.base_url'),
            (string) config('services.onlyfans.user_agent'),
        ));

        $this->app->bind(RefreshHandler::class, SafeRefreshHandler::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
