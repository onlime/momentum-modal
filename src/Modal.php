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
     * Middleware that already ran for the modal request and is not safe to repeat for the base page
     * within the same HTTP request: the cookies are decrypted and the session is started by then.
     *
     * @var array<int, class-string>
     */
    protected const NOT_REPEATABLE = [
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
        // The base page comes from a URL the client has a say in (see redirectURL()), so it is only
        // rendered for someone who could also open it directly: the base request is sent through
        // the middleware of its route first. The route itself is not run at the end of this
        // pipeline, as its result (an Inertia response) is converted later and with the modal
        // request, while a middleware needs a finished HTTP response to return. So the pipeline ends
        // in an empty placeholder response, and $passed tells whether it got there.
        $passed = false;

        $response = (new Pipeline(app()))
            ->send($request)
            ->through($this->baseMiddleware($route))
            ->then(function () use (&$passed): Response {
                $passed = true;

                // What each middleware gets back from $next() in place of the page, as it expects a
                // response there. Not a 200, which Inertia's middleware would treat as an empty response.
                return new Response('', Response::HTTP_NO_CONTENT);
            });

        // - Passed: every middleware let the request through, so $response is only the placeholder
        //   and is dropped. The base page is rendered as before.
        // - Not passed: a middleware answered by itself (e.g. with a redirect), and $response is
        //   that answer. A middleware that denies access has thrown and never gets here.
        return $passed ? $route->run() : $response;
    }

    /**
     * The middleware the base request has to pass: everything the router itself would run for the
     * base route (groups resolved, in priority order), minus NOT_REPEATABLE.
     *
     * An exclusion list on purpose: whatever guards a route, now or in the future, is run for the
     * base page without having to be listed here.
     *
     * @return array<int, mixed>
     */
    protected function baseMiddleware(Route $route): array
    {
        return collect(app(Router::class)->gatherRouteMiddleware($route))
            // Each one is a "Class" or "Class:parameters" string (e.g. "...\Authenticate:web"), or a closure
            ->reject(fn (mixed $middleware): bool => is_string($middleware) && collect(static::NOT_REPEATABLE)->contains(
                // is_a() instead of ===, so that a subclass of EncryptCookies/StartSession counts as well
                fn (string $class): bool => is_a(Str::before($middleware, ':'), $class, true)
            ))
            // The bindings of the base route have always been substituted, also for a route without
            // this middleware: add it at the end, which only stays if it is not in the list already
            ->push(SubstituteBindings::class)
            ->uniqueStrict()
            ->values()
            ->all();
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
