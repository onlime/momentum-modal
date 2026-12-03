<?php

declare(strict_types=1);

namespace Momentum\Modal\Tests\Stubs;

use Closure;
use Illuminate\Http\Request;

class DenyAccess
{
    public function handle(Request $request, Closure $next): never
    {
        abort(403);
    }
}
