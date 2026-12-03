<?php

declare(strict_types=1);

namespace Momentum\Modal\Tests\Stubs;

use Closure;
use Illuminate\Session\Middleware\StartSession;

class CountingStartSession extends StartSession
{
    public static int $runs = 0;

    #[\Override]
    public function handle($request, Closure $next)
    {
        static::$runs++;

        return parent::handle($request, $next);
    }
}
