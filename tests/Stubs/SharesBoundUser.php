<?php

declare(strict_types=1);

namespace Momentum\Modal\Tests\Stubs;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Stands in for an authorization middleware that works on the bound route model.
 */
class SharesBoundUser
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->route('user');

        abort_unless($user instanceof User, 500, 'The route bindings were not substituted.');

        Inertia::share('checkedUser', $user->username);

        return $next($request);
    }
}
