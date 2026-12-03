<?php

declare(strict_types=1);

namespace Momentum\Modal\Tests\Stubs;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RedirectToHome
{
    public function handle(Request $request, Closure $next): RedirectResponse
    {
        return redirect()->route('home');
    }
}
