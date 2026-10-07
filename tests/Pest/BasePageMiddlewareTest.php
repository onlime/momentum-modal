<?php

declare(strict_types=1);

use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Support\Header;
use Inertia\Testing\AssertableInertia;
use Momentum\Modal\Modal;
use Momentum\Modal\Support\ModalHeader;
use Momentum\Modal\Tests\Stubs\CountingStartSession;
use Momentum\Modal\Tests\Stubs\CountsRuns;
use Momentum\Modal\Tests\Stubs\DenyAccess;
use Momentum\Modal\Tests\Stubs\ExampleController;
use Momentum\Modal\Tests\Stubs\ExampleMiddleware;
use Momentum\Modal\Tests\Stubs\RedirectToHome;
use Momentum\Modal\Tests\Stubs\SharesBoundUser;

use function Pest\Laravel\from;
use function Pest\Laravel\get;

// The base page of a modal is taken from the X-Inertia-Modal-Redirect header or the referer, both
// of which the client controls. It must only be rendered for someone who could also open it
// directly, so the base request goes through the middleware of its own route.

beforeEach(function () {
    CountsRuns::$runs = 0;
    CountingStartSession::$runs = 0;
    $this->excluded = (fn () => static::$withoutBaseMiddleware)->bindTo(null, Modal::class)();

    Route::middleware([CountingStartSession::class, ExampleMiddleware::class, SubstituteBindings::class])
        ->group(function () {
            Route::get('/', fn () => inertia()->render('Home'))->name('home');

            Route::get('secret', fn () => inertia()->render('Secret', ['secret' => 'for your eyes only']))
                ->middleware(DenyAccess::class)
                ->name('secret');
            Route::get('secret/modal', fn () => Inertia::modal('Secret/Modal')->baseRoute('secret'))
                ->name('secret.modal');

            Route::get('members', fn () => inertia()->render('Members'))
                ->middleware(RedirectToHome::class)
                ->name('members');

            Route::get('counted', fn () => inertia()->render('Counted'))
                ->middleware(CountsRuns::class)
                ->name('counted');

            Route::get('{user}', [ExampleController::class, 'user'])
                ->middleware(SharesBoundUser::class)
                ->name('users.show');
            Route::get('{user}/{tweet}', [ExampleController::class, 'tweet'])->name('users.tweets.show');
        });
});

afterEach(function () {
    $excluded = $this->excluded;

    (fn () => static::$withoutBaseMiddleware = $excluded)->bindTo(null, Modal::class)();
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

test('a base middleware runs once', function () {
    $user = user();
    $tweet = tweet($user);

    get(route('users.tweets.show', [$user, $tweet]), [ModalHeader::REDIRECT => route('counted')])
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Counted'));

    expect(CountsRuns::$runs)->toBe(1);
});

test('the session is not started a second time for the base page', function () {
    $user = user();
    $tweet = tweet($user);

    get(route('users.tweets.show', [$user, $tweet]))->assertSuccessful();

    // CountingStartSession is a subclass of StartSession and part of both the modal and the base route
    expect(CountingStartSession::$runs)->toBe(1);
});

test('further middleware can be kept from running for the base page', function () {
    Modal::withoutBaseMiddleware(CountsRuns::class);

    $user = user();
    $tweet = tweet($user);

    get(route('users.tweets.show', [$user, $tweet]), [ModalHeader::REDIRECT => route('counted')])
        ->assertSuccessful();

    expect(CountsRuns::$runs)->toBe(0);
});
