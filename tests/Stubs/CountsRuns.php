<?php

declare(strict_types=1);

namespace Momentum\Modal\Tests\Stubs;

use Closure;
use Illuminate\Http\Request;

class CountsRuns
{
    public static int $runs = 0;

    public function handle(Request $request, Closure $next): mixed
    {
        static::$runs++;

        return $next($request);
    }
}
