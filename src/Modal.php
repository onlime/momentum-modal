<?php

declare(strict_types=1);

namespace Momentum\Modal;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Str;
use Inertia\Support\Header;
use Momentum\Modal\Support\ModalHeader;

class Modal implements Responsable
{
    /**
     * Middleware of the base route that is not run again for the base page. It already ran for the
     * modal request, and is not safe to repeat within the same HTTP request: the cookies are
     * decrypted and the session is started by then.
     *
     * @var array<int, class-string>
     */
    protected static array $withoutBaseMiddleware = [
        EncryptCookies::class,
        StartSession::class,
    ];

    protected string $baseURL;

    public function __construct(
        protected string $component,
        protected array|Arrayable $props = []
    ) {
    }

    public function baseRoute(string $name, mixed $parameters = [], bool $absolute = true): static
    {
        $this->baseURL = route($name, $parameters, $absolute);

        return $this;
    }

    public function basePageRoute(string $name, mixed $parameters = [], bool $absolute = true): static
    {
        return $this->baseRoute($name, $parameters, $absolute);
    }

    public function baseURL(string $url): static
    {
        $this->baseURL = $url;

        return $this;
    }

    /**
     * Exclude further middleware (or subclasses of it) from being run again for the base page.
     *
     * @param  class-string|array<int, class-string>  $middleware
     */
    public static function withoutBaseMiddleware(string|array $middleware): void
    {
        static::$withoutBaseMiddleware = array_values(array_unique([
            ...static::$withoutBaseMiddleware,
            ...(array) $middleware,
        ]));
    }

    public function with(array $props): static
    {
        $this->props = $props;

        return $this;
    }

    public function render(): mixed
    {
        /** @phpstan-ignore-next-line */
        inertia()->share(['modal' => $this->component()]);

        // render background component on first visit
        if (request()->header(Header::INERTIA) && request()->header(Header::PARTIAL_COMPONENT)) {
            /** @phpstan-ignore-next-line */
            return inertia()->render(request()->header(Header::PARTIAL_COMPONENT));
        }

        /** @var Request $originalRequest */
        $originalRequest = app('request');

        $request = Request::create(
            $this->redirectURL(),
            Request::METHOD_GET,
            $originalRequest->query->all(),
            $originalRequest->cookies->all(),
            $originalRequest->files->all(),
            $originalRequest->server->all(),
            $originalRequest->getContent()
        );

        /** @var \Illuminate\Routing\Router */
        $router = app('router');

        $baseRoute = $router->getRoutes()->match($request);

        $request->headers->replace($originalRequest->headers->all());

        $request->setJson($originalRequest->json())
            ->setUserResolver(fn () => $originalRequest->getUserResolver())
            ->setRouteResolver(fn () => $baseRoute)
            ->setLaravelSession($originalRequest->session());

        app()->instance('request', $request);

        return $this->handleRoute($request, $baseRoute);
    }

    protected function handleRoute(Request $request, Route $route): mixed
    {
        // The base page comes from a URL the client has a say in (see redirectURL()), so it must
        // only be rendered for someone who could also open it directly.
        $response = $this->passThroughBaseMiddleware($request, $route);

        return $response ?? $route->run();
    }

    /**
     * Send the base request through the middleware of its own route: authentication, authorization
     * and whatever else guards the page. The route model bindings are substituted on the way.
     *
     * Returns the response of a middleware that did not let the request pass (e.g. a redirect), or
     * null if the base page may be rendered. A middleware that aborts simply throws.
     */
    protected function passThroughBaseMiddleware(Request $request, Route $route): mixed
    {
        $passed = false;

        $response = (new Pipeline(app()))
            ->send($request)
            ->through($this->baseMiddleware($route))
            ->then(function () use (&$passed) {
                $passed = true;

                // Just a placeholder for the middleware to return, the route is run afterwards.
                // Deliberately not a 200, which Inertia's middleware treats as an empty response.
                return new Response('', Response::HTTP_NO_CONTENT);
            });

        return $passed ? null : $response;
    }

    /**
     * @return array<int, mixed>
     */
    protected function baseMiddleware(Route $route): array
    {
        /** @var Router */
        $router = app('router');

        $middleware = array_values(array_filter(
            $router->gatherRouteMiddleware($route),
            fn (mixed $middleware) => ! $this->isExcludedBaseMiddleware($middleware)
        ));

        // The bindings have always been substituted for the base route, whatever its middleware.
        foreach ($middleware as $name) {
            if (is_string($name) && is_a(Str::before($name, ':'), SubstituteBindings::class, true)) {
                return $middleware;
            }
        }

        return [...$middleware, SubstituteBindings::class];
    }

    protected function isExcludedBaseMiddleware(mixed $middleware): bool
    {
        if (! is_string($middleware)) {
            return false;
        }

        $class = Str::before($middleware, ':');

        foreach (static::$withoutBaseMiddleware as $excluded) {
            if (is_a($class, $excluded, true)) {
                return true;
            }
        }

        return false;
    }

    protected function component(): array
    {
        return [
            'component' => $this->component,
            'baseURL' => $this->baseURL,
            'redirectURL' => $this->redirectURL(),
            'props' => $this->props,
            'key' => request()->header(ModalHeader::KEY, Str::uuid()->toString()),
            'nonce' => Str::uuid()->toString(),
        ];
    }

    protected function redirectURL(): string
    {
        if (request()->header(ModalHeader::REDIRECT)) {
            return request()->header(ModalHeader::REDIRECT);
        }

        $referer = request()->headers->get('referer');

        if (request()->header(Header::INERTIA) && $referer && $referer != url()->current()) {
            return $referer;
        }

        return $this->baseURL;
    }

    public function toResponse($request)
    {
        $response = $this->render();

        if ($response instanceof Responsable) {
            return $response->toResponse($request);
        }

        return $response;
    }
}
