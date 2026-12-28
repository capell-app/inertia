<?php

declare(strict_types=1);

use Capell\Core\Enums\FrontendRuntime;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Theme;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Support\Render\FrontendResponseRendererRegistry;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Inertia\Actions\BuildInertiaPagePropsAction;
use Capell\Inertia\Actions\ResolveInertiaAdapterKeyAction;
use Capell\Inertia\Actions\ResolveInertiaComponentNameAction;
use Capell\Inertia\Actions\ResolveInertiaRootViewAction;
use Capell\Inertia\Data\InertiaAdapterData;
use Capell\Inertia\Facades\CapellInertia;
use Capell\Inertia\Health\InertiaHealthCheck;
use Capell\Inertia\Http\Middleware\HandleInertiaRequests;
use Capell\Inertia\Rendering\CapellInertiaResponseRenderer;
use Capell\Inertia\Support\InertiaAdapterRegistry;
use Capell\Inertia\Tests\InertiaTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Inertia\Ssr\Gateway;

use function Pest\Laravel\get;
use function Pest\Laravel\head;

use Symfony\Component\HttpFoundation\Response;

require_once __DIR__ . '/../InertiaTestCase.php';

uses(InertiaTestCase::class);

it('registers the inertia renderer and middleware on the frontend route stack', function (): void {
    $middleware = resolve(FrontendRouteMiddlewareRegistry::class)->all();
    $webMiddlewareIndex = array_search('web', $middleware, true);
    $inertiaMiddlewareIndex = array_search(HandleInertiaRequests::class, $middleware, true);

    throw_if($webMiddlewareIndex === false, RuntimeException::class, 'Web middleware was not registered.');
    throw_if($inertiaMiddlewareIndex === false, RuntimeException::class, 'Inertia middleware was not registered.');

    expect(resolve(FrontendResponseRendererRegistry::class)->has(FrontendRuntime::Inertia))->toBeTrue()
        ->and($middleware)->toContain(HandleInertiaRequests::class)
        ->and($inertiaMiddlewareIndex)->toBeGreaterThan($webMiddlewareIndex);
});

it('shares namespaced capell inertia props through the middleware', function (): void {
    config()->set('capell-inertia.adapter', 'react');

    $shared = resolve(HandleInertiaRequests::class)->share(request());
    $capell = $shared['capell'] ?? null;
    throw_unless(is_array($capell), RuntimeException::class, 'Expected shared Capell inertia props.');

    expect($shared)->toHaveKey('capell')
        ->and($capell['adapter'] ?? null)->toBe('react');

    config()->set('capell-inertia.adapter', ['invalid']);

    $shared = resolve(HandleInertiaRequests::class)->share(request());
    $capell = $shared['capell'] ?? null;
    throw_unless(is_array($capell), RuntimeException::class, 'Expected shared Capell inertia props.');

    expect($capell['adapter'] ?? null)->toBe('vue');
});

it('tracks registered inertia adapters and resolves the configured active adapter', function (): void {
    $registry = new InertiaAdapterRegistry;
    $vueAdapter = new InertiaAdapterData(
        key: 'vue',
        packageName: 'capell-app/inertia-vue-adapter',
        npmDependencies: ['@inertiajs/vue3' => '^2.0'],
        buildPath: 'resources/js/app.js',
        entrypoint: 'resources/js/app.js',
        components: ['Capell/Page' => 'resources/js/Pages/Capell/Page.vue'],
    );
    $reactAdapter = new InertiaAdapterData(
        key: 'react',
        packageName: 'capell-app/inertia-react-adapter',
        npmDependencies: ['@inertiajs/react' => '^2.0'],
        buildPath: 'resources/js/app.jsx',
        entrypoint: 'resources/js/app.jsx',
        components: ['Capell/Page' => 'resources/js/Pages/Capell/Page.jsx'],
    );

    config()->set('capell-inertia.adapter', 'react');

    expect($registry->register($vueAdapter))->toBe($registry)
        ->and($registry->register($reactAdapter))->toBe($registry)
        ->and($registry->all())->toHaveKeys(['vue', 'react'])
        ->and($registry->get('missing'))->toBeNull()
        ->and($registry->active())->toBe($reactAdapter);

    config()->set('capell-inertia.adapter', ['invalid']);

    expect($registry->active())->toBe($vueAdapter)
        ->and(ResolveInertiaAdapterKeyAction::run(''))->toBe('vue')
        ->and(ResolveInertiaAdapterKeyAction::run(' react '))->toBe('react');
});

it('sanitizes root view and component config values', function (): void {
    config()->set('capell-inertia.root_view', ['invalid']);

    expect(ResolveInertiaRootViewAction::run(['invalid']))->toBe('capell-inertia::app')
        ->and(ResolveInertiaRootViewAction::run(' inertia-test::app '))->toBe('capell-inertia::app')
        ->and(ResolveInertiaComponentNameAction::run(['invalid']))->toBe('Capell/Page')
        ->and(ResolveInertiaComponentNameAction::run(' Capell/CustomPage '))->toBe('Capell/CustomPage')
        ->and(ResolveInertiaComponentNameAction::run('', 'Capell/Fallback'))->toBe('Capell/Fallback')
        ->and(resolve(HandleInertiaRequests::class)->rootView(request()))->toBe('capell-inertia::app');
});

it('uses a sanitized adapter key in public page props', function (): void {
    config()->set('capell-inertia.adapter', ['invalid']);

    $props = BuildInertiaPagePropsAction::run(new FrontendRenderContextData(
        page: null,
        site: null,
        language: null,
        layout: null,
        theme: null,
    ));

    expect(data_get($props, 'runtime.adapter'))->toBe('vue');
});

it('uses sanitized root view and component values for public page rendering', function (): void {
    config()->set('capell-inertia.root_view', ['invalid']);
    config()->set('capell-inertia.page_component', ['invalid']);

    $pageType = Blueprint::factory()->page()->default()->create();
    $page = Page::factory()->type($pageType)->create(['name' => 'Inertia Page']);
    $request = Request::create('/inertia-page', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
    app()->instance('request', $request);

    $response = (new CapellInertiaResponseRenderer)->render(new FrontendRenderContextData(
        page: $page,
        site: null,
        language: null,
        layout: null,
        theme: null,
    ));

    $payload = json_decode((string) $response->getContent(), associative: true, flags: JSON_THROW_ON_ERROR);

    $payloadData = is_array($payload) ? $payload : [];

    expect($payloadData['component'] ?? null)->toBe('Capell/Page');
});

it('reports inertia bridge health from registered renderer and middleware services', function (): void {
    resolve(InertiaAdapterRegistry::class)->register(new InertiaAdapterData(
        key: 'vue',
        packageName: 'capell-app/inertia-vue-adapter',
        npmDependencies: ['@inertiajs/vue3' => '^2.0'],
        buildPath: 'resources/js/app.js',
        entrypoint: 'resources/js/app.js',
        components: ['Capell/Page' => 'resources/js/Pages/Capell/Page.vue'],
    ));

    $health = new InertiaHealthCheck;
    $diagnostics = $health->runDiagnostics();

    expect(InertiaHealthCheck::compatibleCapellApiVersion())->toBe('^1.0')
        ->and($health->rendererRegistered())->toBeTrue()
        ->and($health->middlewareRegistered())->toBeTrue()
        ->and($health->adapterReadinessCheck()->passed)->toBeTrue()
        ->and($health->adapterReadinessCheck()->message)->toContain('resources/js/app.js')
        ->and($health->adapterReadinessCheck()->message)->toContain('1 component')
        ->and($health->adapterReadinessCheck()->message)->toContain('1 npm dependency')
        ->and($diagnostics)->toHaveCount(3)
        ->and($health->passes())->toBeTrue();
});

it('reports a missing configured inertia adapter in health diagnostics', function (): void {
    config()->set('capell-inertia.adapter', 'react');

    $check = (new InertiaHealthCheck)->adapterReadinessCheck();

    expect($check->passed)->toBeFalse()
        ->and($check->message)->toContain('react')
        ->and($check->remediation)->not->toBeNull();
});

it('renders package route responses through the capell inertia helper', function (): void {
    View::addNamespace('inertia-test', __DIR__ . '/../Fixtures/views');
    config()->set('capell-inertia.root_view', 'inertia-test::app');
    config()->set('capell-inertia.allowed_root_views', ['capell-inertia::app', 'inertia-test::app']);

    Route::middleware([HandleInertiaRequests::class])->get('/_test/inertia', fn (): Response => CapellInertia::render('Capell/Test', ['message' => 'ok']));

    get('/_test/inertia')
        ->assertOk()
        ->assertSee('data-page=', false)
        ->assertSee('Capell\\/Test', false);

    get('/_test/inertia', inertiaBridgeRequestHeaders())
        ->assertOk()
        ->assertJsonPath('component', 'Capell/Test')
        ->assertJsonPath('props.message', 'ok');
});

it('uses sanitized root view and component values for package route responses', function (): void {
    config()->set('capell-inertia.root_view', ['invalid']);

    Route::middleware([HandleInertiaRequests::class])->get('/_test/inertia-sanitized', fn (): Response => CapellInertia::render(' Capell/Test ', [
        'message' => 'ok',
    ]));

    get('/_test/inertia-sanitized', inertiaBridgeRequestHeaders())
        ->assertOk()
        ->assertJsonPath('component', 'Capell/Test')
        ->assertJsonPath('props.message', 'ok');

    expect(resolve(HandleInertiaRequests::class)->rootView(request()))->toBe('capell-inertia::app');
});

it('applies optional response status through the shared inertia response renderer', function (): void {
    Route::middleware([HandleInertiaRequests::class])->get('/_test/inertia-status', fn (): Response => CapellInertia::render('Capell/Test', [
        'message' => 'accepted',
    ], 202));

    get('/_test/inertia-status', inertiaBridgeRequestHeaders())
        ->assertStatus(202)
        ->assertJsonPath('component', 'Capell/Test')
        ->assertJsonPath('props.message', 'accepted');
});

it('rejects package route initial html when inertia props expose authoring markers', function (): void {
    $this->withoutExceptionHandling();
    View::addNamespace('inertia-test', __DIR__ . '/../Fixtures/views');
    config()->set('capell-inertia.root_view', 'inertia-test::app');
    config()->set('capell-inertia.allowed_root_views', ['capell-inertia::app', 'inertia-test::app']);

    Route::middleware([HandleInertiaRequests::class])->get('/_test/inertia-unsafe', fn (): Response => CapellInertia::render('Capell/Test', [
        'model_id' => 123,
    ]));

    expect(fn (): TestResponse => get('/_test/inertia-unsafe'))
        ->toThrow(RuntimeException::class, 'Public HTML contains an authoring marker');
});

/** @return array{X-Inertia: string, X-Inertia-Version: string} */
function inertiaBridgeRequestHeaders(): array
{
    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => inertiaBridgeAssetVersion(),
    ];
}

function inertiaBridgeAssetVersion(): string
{
    $assetUrl = config('app.asset_url');

    if (is_string($assetUrl) && $assetUrl !== '') {
        return hash('xxh128', $assetUrl);
    }

    foreach ([public_path('build/manifest.json'), public_path('mix-manifest.json')] as $manifestPath) {
        if (is_file($manifestPath)) {
            $hash = hash_file('xxh128', $manifestPath);

            return is_string($hash) ? $hash : '';
        }
    }

    return '';
}

it('renders the bridge shell with the shared head and an Inertia mount', function (): void {
    app()->instance(Gateway::class, new class implements Gateway
    {
        #[Override]
        public function dispatch(array $page): Inertia\Ssr\Response
        {
            return new Inertia\Ssr\Response('<title>Inertia title</title>', '<div id="app">Bridge customer content</div>');
        }
    });
    $theme = new Theme(['key' => 'default']);
    resolve(FrontendState::class)->withTheme($theme);
    $page = Page::factory()->withTranslations()->create();
    resolve(FrontendState::class)->withPage($page)->withSite($page->site)->withLayout($page->layout);
    resolve(FrontendState::class)->withLanguage(Language::factory()->english()->create());
    $html = view('capell-inertia::app', [
        'layout' => new Layout(['key' => 'default']),
        'theme' => $theme,
        'page' => ['component' => 'Capell/Page', 'props' => ['title' => 'Bridge customer content']],
    ])->render();
    expect($html)->toContain('<head', '<body', 'Bridge customer content', 'id="app"', 'Inertia title');
});

// Bug caught: Inertia adds "Vary: X-Inertia" to every public page, also on a site whose pages Blade draws, and the page
// cache stores no page with a Vary it cannot serve. No page of such a site was ever stored.
it('leaves the Vary header of a page Inertia did not draw alone', function (string $path, array $headers, array $vary): void {
    Route::middleware([HandleInertiaRequests::class])->group(function (): void {
        Route::get('/_test/blade', fn (): Response => response('<main>Blade</main>', 200, ['Content-Type' => 'text/html']));
        Route::get('/_test/blade-varies', fn (): Response => response('<main>Blade</main>', 200, ['Content-Type' => 'text/html', 'Vary' => 'Accept-Language']));
        Route::get('/_test/inertia-first-page', fn (): Response => response('<div id="app" data-page="{}"></div>', 200, ['Content-Type' => 'text/html']));
        Route::get('/_test/data', fn (): Response => response('{}', 200, ['Content-Type' => 'application/json']));
    });

    expect(get($path, $headers)->baseResponse->getVary())->toBe($vary);
})->with([
    'a Blade page' => ['/_test/blade', [], []],
    'a Blade page with its own Vary' => ['/_test/blade-varies', [], ['Accept-Language']],
    'a Blade page asked for by Inertia' => ['/_test/blade', ['X-Inertia-Partial-Component' => 'Capell/Test'], ['X-Inertia']],
    'the first page of an Inertia site' => ['/_test/inertia-first-page', [], ['X-Inertia']],
    'an answer that is not a page' => ['/_test/data', [], ['X-Inertia']],
]);

it('keeps the Vary header on a HEAD request, whose answer does not show what drew the page', function (): void {
    Route::middleware([HandleInertiaRequests::class])
        ->get('/_test/head', fn (): Response => response('<div id="app" data-page="{}"></div>', 200, ['Content-Type' => 'text/html']));

    $response = head('/_test/head')->assertOk();

    expect($response->baseResponse->getVary())->toBe(['X-Inertia']);
});
