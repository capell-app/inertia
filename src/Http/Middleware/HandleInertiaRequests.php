<?php

declare(strict_types=1);

namespace Capell\Inertia\Http\Middleware;

use Capell\Inertia\Actions\ResolveInertiaAdapterKeyAction;
use Capell\Inertia\Actions\ResolveInertiaRootViewAction;
use Closure;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Override;
use Symfony\Component\HttpFoundation\Response;

class HandleInertiaRequests extends Middleware
{
    /** @var string */
    protected $rootView = 'capell-inertia::app';

    /**
     * Inertia adds "Vary: X-Inertia" to every response of the public pages. Only a page drawn by Inertia has a second,
     * JSON form at the same address; any other page would only be kept out of the page cache by it.
     *
     * @param  Closure(Request): Response  $next
     */
    #[Override]
    public function handle(Request $request, Closure $next): Response
    {
        $ownVary = null;
        $response = parent::handle($request, static function (Request $request) use ($next, &$ownVary): Response {
            $response = $next($request);
            $ownVary = $response->getVary();

            return $response;
        });

        // Older Inertia releases replace the page's own Vary, so what the page sent is put back as it was.
        if ($ownVary !== null && ! $this->isInertiaRequest($request) && $this->isPlainPage($response)) {
            $ownVary === [] ? $response->headers->remove('Vary') : $response->setVary($ownVary);
        }

        return $response;
    }

    #[Override]
    public function rootView(Request $request): string
    {
        return ResolveInertiaRootViewAction::run(config('capell-inertia.root_view', $this->rootView));
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'capell' => [
                'adapter' => ResolveInertiaAdapterKeyAction::run(),
            ],
        ];
    }

    private function isInertiaRequest(Request $request): bool
    {
        return array_any(array_keys($request->headers->all()), static fn (string $header): bool => str_starts_with($header, 'x-inertia'));
    }

    /**
     * Anything that might be Inertia's keeps the header: its first page always carries a data-page attribute, and the
     * answer to a HEAD request no longer shows what it was.
     */
    private function isPlainPage(Response $response): bool
    {
        $content = $response->getContent();

        return in_array($response->getStatusCode(), [Response::HTTP_OK, Response::HTTP_NOT_FOUND], true)
            && str_contains((string) $response->headers->get('Content-Type'), 'text/html')
            && is_string($content)
            && $content !== ''
            && preg_match('/\sdata-page\s*=/i', $content) === 0;
    }
}
