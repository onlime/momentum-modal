<?php

declare(strict_types=1);

namespace Momentum\Modal\Tests\Stubs;

use Closure;
use Illuminate\Cookie\Middleware\EncryptCookies;

class CountingEncryptCookies extends EncryptCookies
{
    public static int $runs = 0;

    #[\Override]
    public function handle($request, Closure $next)
    {
        static::$runs++;

        return parent::handle($request, $next);
    }
}
