<?php

declare(strict_types=1);

use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Support\Header;
use Inertia\Testing\AssertableInertia;
use Momentum\Modal\Support\ModalHeader;
use Momentum\Modal\Tests\Stubs\CountingEncryptCookies;
use Momentum\Modal\Tests\Stubs\CountingStartSession;
use Momentum\Modal\Tests\Stubs\CountsRuns;
use Momentum\Modal\Tests\Stubs\DenyAccess;
use Momentum\Modal\Tests\Stubs\ExampleController;
use Momentum\Modal\Tests\Stubs\ExampleMiddleware;
use Momentum\Modal\Tests\Stubs\RedirectToHome;
use Momentum\Modal\Tests\Stubs\SharesBoundUser;
use Momentum\Modal\Tests\Stubs\User;

use function Pest\Laravel\from;
use function Pest\Laravel\get;

// The base page of a modal is taken from the X-Inertia-Modal-Redirect header or the referer, both
// of which the client controls. It must only be rendered for someone who could also open it
// directly, so the base request goes through the middleware of its own route.

beforeEach(function () {
    CountsRuns::$runs = 0;
    CountingEncryptCookies::$runs = 0;
    CountingStartSession::$runs = 0;

    // The router hands out class names for most middleware, but an alias can also stand for a closure
    Route::aliasMiddleware('deny', fn () => abort(403));

    // An explicit binding only takes the raw route parameter, so it must not be resolved a second time
    Route::bind('account', fn (string $value) => User::findOrFail($value));

    $session = [CountingEncryptCookies::class, CountingStartSession::class, ExampleMiddleware::class];

    Route::middleware([...$session, SubstituteBindings::class])->group(function () {
        Route::get('/', fn () => inertia()->render('Home'))->name('home');

        Route::get('secret', fn () => inertia()->render('Secret', ['secret' => 'for your eyes only']))
            ->middleware(DenyAccess::class)
            ->name('secret');
        Route::get('secret/modal', fn () => Inertia::modal('Secret/Modal')->baseRoute('secret'))
            ->name('secret.modal');
        Route::get('secret/closure', fn () => inertia()->render('Secret', ['secret' => 'for your eyes only']))
            ->middleware('deny')
            ->name('secret.closure');

        Route::get('members', fn () => inertia()->render('Members'))
            ->middleware(RedirectToHome::class)
            ->name('members');

        Route::get('counted', fn () => inertia()->render('Counted'))
            ->middleware(CountsRuns::class)
            ->name('counted');

        // Reads its flash data only when the page is rendered, as shared props usually do
        Route::get('flashed', fn () => inertia()->render('Flashed', ['message' => fn () => session('message')]))
            ->name('flashed');
        Route::get('flashed/modal', fn () => Inertia::modal('Flashed/Modal')->baseRoute('flashed'))
            ->name('flashed.modal');
        Route::get('flash', fn () => redirect()->route('flashed.modal')->with('message', 'Saved.'))
            ->name('flash');

        Route::get('accounts/{account}', fn (User $account) => inertia()->render('Accounts/Show', ['account' => $account]))
            ->name('accounts.show');
        Route::get('accounts/{account}/modal', fn (User $account) => Inertia::modal('Accounts/Modal')->baseRoute('accounts.show', $account))
            ->name('accounts.modal');
    });

    // A base route that does not substitute its bindings itself
    Route::middleware($session)->group(function () {
        Route::get('unbound/{user}', [ExampleController::class, 'user'])->name('unbound.users.show');
        Route::get('unbound/{user}/modal', fn (string $user) => Inertia::modal('Unbound/Modal')->baseRoute('unbound.users.show', $user))
            ->name('unbound.users.modal');
    });

    Route::middleware([...$session, SubstituteBindings::class])->group(function () {
        Route::get('{user}', [ExampleController::class, 'user'])
            ->middleware(SharesBoundUser::class)
            ->name('users.show');
        Route::get('{user}/{tweet}', [ExampleController::class, 'tweet'])->name('users.tweets.show');
    });
});

test('a base page named by the redirect header is not rendered when its middleware denies it', function () {
    $user = user();
    $tweet = tweet($user);

    get(route('users.tweets.show', [$user, $tweet]), [ModalHeader::REDIRECT => route('secret')])
        ->assertForbidden()
        ->assertDontSee('for your eyes only');
});

test('a base page named by the referer is not rendered when its middleware denies it', function () {
    $user = user();
    $tweet = tweet($user);

    from(route('secret'))
        ->get(route('users.tweets.show', [$user, $tweet]), [Header::INERTIA => true])
        ->assertForbidden()
        ->assertDontSee('for your eyes only');
});

test('a base page declared by the controller is not rendered when its middleware denies it', function () {
    get(route('secret.modal'))
        ->assertForbidden()
        ->assertDontSee('for your eyes only');
});

test('a base middleware that is a closure is run as well', function () {
    $user = user();
    $tweet = tweet($user);

    get(route('users.tweets.show', [$user, $tweet]), [ModalHeader::REDIRECT => route('secret.closure')])
        ->assertForbidden()
        ->assertDontSee('for your eyes only');
});

test('a base middleware that responds instead of passing on decides the response', function () {
    $user = user();
    $tweet = tweet($user);

    get(route('users.tweets.show', [$user, $tweet]), [ModalHeader::REDIRECT => route('members')])
        ->assertRedirect(route('home'));
});

test('the base middleware runs on the bound route models, before the base page is rendered', function () {
    $user = user();
    $tweet = tweet($user);

    get(route('users.tweets.show', [$user, $tweet]))
        ->assertSuccessful()
        ->assertInertia(function (AssertableInertia $page) use ($user) {
            $page->component('Users/Show')
                ->where('checkedUser', $user->username)
                ->where('user.username', $user->username)
                ->where('modal.component', 'Tweets/Show');
        });
});

test('the bindings of a base route are substituted even if it does not have the middleware', function () {
    $user = user();

    get(route('unbound.users.modal', $user))
        ->assertSuccessful()
        ->assertInertia(function (AssertableInertia $page) use ($user) {
            $page->component('Users/Show')
                ->where('user.username', $user->username)
                ->where('modal.component', 'Unbound/Modal');
        });
});

test('the bindings of a base route are substituted only once', function () {
    $user = user();

    get(route('accounts.modal', $user))
        ->assertSuccessful()
        ->assertInertia(function (AssertableInertia $page) use ($user) {
            $page->component('Accounts/Show')
                ->where('account.username', $user->username)
                ->where('modal.component', 'Accounts/Modal');
        });
});

test('a base middleware runs once', function () {
    $user = user();
    $tweet = tweet($user);

    get(route('users.tweets.show', [$user, $tweet]), [ModalHeader::REDIRECT => route('counted')])
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Counted'));

    expect(CountsRuns::$runs)->toBe(1);
});

test('the cookies are not decrypted and the session is not started a second time for the base page', function () {
    $user = user();
    $tweet = tweet($user);

    get(route('users.tweets.show', [$user, $tweet]))->assertSuccessful();

    // Both are subclasses of the framework's middleware, and part of the modal and of the base route
    expect(CountingEncryptCookies::$runs)->toBe(1)
        ->and(CountingStartSession::$runs)->toBe(1);
});

test('data flashed onto a modal URL is still there when the base page is rendered', function () {
    // The reason why the session must not be started again: its second run would save the session
    // before the base page is rendered, and saving ages the flash data.
    get(route('flash'))->assertRedirect(route('flashed.modal'));

    get(route('flashed.modal'))
        ->assertSuccessful()
        ->assertInertia(function (AssertableInertia $page) {
            $page->component('Flashed')
                ->where('message', 'Saved.')
                ->where('modal.component', 'Flashed/Modal');
        });
});
