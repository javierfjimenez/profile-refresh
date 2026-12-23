<?php

namespace Tests\Feature\Incident;

use App\Legacy\BrokenRefreshHandler;
use App\Profiles\RefreshHandler;
use App\Profiles\SafeRefreshHandler;
use LogicException;
use Tests\TestCase;

class BrokenHandlerGuardTest extends TestCase
{
    public function test_the_broken_handler_cannot_be_built_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->expectException(LogicException::class);

        new BrokenRefreshHandler;
    }

    public function test_the_container_resolves_the_safe_handler(): void
    {
        $this->assertInstanceOf(SafeRefreshHandler::class, app(RefreshHandler::class));
    }
}
