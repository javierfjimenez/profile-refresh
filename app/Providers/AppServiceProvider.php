<?php

namespace App\Providers;

use App\Profiles\FansApiSource;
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
