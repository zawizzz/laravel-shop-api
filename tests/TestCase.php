<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Drops any user the auth guard has already resolved.
     *
     * A test issues several requests against one booted application, and the
     * guard caches the user it resolved for the first of them. In production
     * every request starts from nothing, so a token revoked half way through a
     * test must stop working immediately. Call this between the request that
     * revokes a token and the request that should be rejected because of it.
     */
    protected function forgetResolvedUser(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }
}
