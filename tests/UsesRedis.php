<?php

namespace Tests;

use Illuminate\Support\Facades\Redis;
use Throwable;

/** Real Redis on database 15 (phpunit.xml), flushed per test. */
trait UsesRedis
{
    protected function setUpRedis(): void
    {
        try {
            Redis::connection()->ping();
        } catch (Throwable) {
            $this->markTestSkipped('Redis is not running (docker compose up -d).');
        }

        if ((string) config('database.redis.default.database') !== '15') {
            $this->fail('Refusing to flush a Redis database other than 15.');
        }

        Redis::connection()->flushdb();
    }
}
