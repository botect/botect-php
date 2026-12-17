<?php

declare(strict_types=1);
use Botect\ApiClient;
use Botect\Botect;
use Botect\ClientIp;
use Botect\Configuration;
use Botect\Contracts\Dispatcher;
use Botect\Contracts\HttpTransport;
use Botect\Delivery;
use Botect\Exceptions\DeliveryException;
use Botect\Http\Response;
use Botect\Laravel\BotectServiceProvider;
use Botect\Laravel\Contracts\ClientIpResolver;
use Botect\Laravel\Contracts\LoggedInResolver;
use Botect\Laravel\Contracts\VerdictHandler;
use Botect\Laravel\DefaultLoggedInResolver;
use Botect\Laravel\Http\IngestController;
use Botect\Laravel\Jobs\DeliverJob;
use Botect\Laravel\LaravelHttpTransport;
use Botect\Laravel\LoggedInResolverFactory;
use Botect\Laravel\LoggedInState;
use Botect\Laravel\Middleware\TrackPage;
use Botect\Laravel\QueueDispatcher;
use Botect\Laravel\WebBotAuthRequestFactory;
use Botect\Operation;
use Botect\Testing\FakeDispatcher;
use Botect\Tests\FakeLogger;
use Botect\Tests\FakeTransport;
use Botect\Verdict;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class AlwaysLoggedInResolver implements LoggedInResolver
{
    public function loggedIn(Request $request): ?bool
    {
        return true;
    }
}

final class ThrowingLoggedInResolver implements LoggedInResolver
{
    public function loggedIn(Request $request): ?bool
    {
        throw new RuntimeException('Application auth failed.');
    }
}

beforeEach(function (): void {
    $this->dispatcher = new FakeDispatcher;
    $this->transport = new FakeTransport;
    $this->app->instance(Dispatcher::class, $this->dispatcher);
    $this->app->instance(HttpTransport::class, $this->transport);
});

test('provider resolves shared SDK and Blade uses the real collector contract', function (): void {
    expect($this->app->make(Botect::class))->toBeInstanceOf(Botect::class)
        ->and(Blade::render('@botect("csp-value")'))->toContain('data-site-key="pk_test"', 'nonce="csp-value"', 'https://api.botect.ai/v1/events')
        ->and($this->transport->requests)->toBe([]);
    config(['botect.site_key' => '']);
    expect(Blade::render('@botect'))->toBe('');
});

test('tracking emits a signed HttpOnly cookie and an asynchronous sanitized page hit', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    Route::get('/members/{email}', fn () => response('<html><head></head><body>ok</body></html>', 200, ['Content-Type' => 'text/html', 'ETag' => 'old', 'Content-Length' => '42']))->middleware('botect.track');
    $response = $this->get('/members/alice@example.com?secret=x');
    $response->assertOk()->assertSee('data-botect-sdk', false)->assertHeaderMissing('ETag')->assertHeaderMissing('Content-Length');
    $cookies = $response->headers->getCookies();
    expect($cookies)->toHaveCount(1)->and($cookies[0]->isHttpOnly())->toBeTrue()
        ->and($cookies[0]->getSameSite())->toBe('lax')->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->dispatcher->forOperation(Operation::RecordPage))->toHaveCount(1)
        ->and($this->dispatcher->deliveries[0]->payload)->not->toHaveKey('web_bot_auth')
        ->and($this->dispatcher->deliveries[0]->payload['logged_in'])->toBeFalse()
        ->and(json_encode($this->dispatcher->deliveries[0]->payload))->not->toContain('alice', 'secret')
        ->and($this->transport->requests)->toBe([]);
});

test('tracking uses a configured login resolver', function (): void {
    config([
        'botect.server_ingest_enabled' => true,
        'botect.tracking.enabled' => true,
        'botect.logged_in.resolver' => AlwaysLoggedInResolver::class,
    ]);
    Route::get('/signed-in', fn () => response('<html><head></head><body>ok</body></html>'))->middleware('botect.track');

    $this->get('/signed-in')->assertOk();

    expect($this->dispatcher->forOperation(Operation::RecordPage)[0]->payload['logged_in'])->toBeTrue();
});

test('tracking omits login state when the resolver is disabled', function (): void {
    config([
        'botect.server_ingest_enabled' => true,
        'botect.tracking.enabled' => true,
        'botect.logged_in.resolver' => null,
    ]);
    Route::get('/unknown-state', fn () => response('<html><head></head><body>ok</body></html>'))->middleware('botect.track');

    $this->get('/unknown-state')->assertOk();

    expect($this->dispatcher->forOperation(Operation::RecordPage)[0]->payload)->not->toHaveKey('logged_in');
});

test('a throwing login resolver never breaks the host page', function (): void {
    config([
        'botect.server_ingest_enabled' => true,
        'botect.tracking.enabled' => true,
        'botect.logged_in.resolver' => ThrowingLoggedInResolver::class,
    ]);
    Route::get('/auth-unavailable', fn () => response('<html><head></head><body>ok</body></html>'))->middleware('botect.track');

    $this->get('/auth-unavailable')->assertOk();

    expect($this->dispatcher->forOperation(Operation::RecordPage)[0]->payload)->not->toHaveKey('logged_in');
});

test('login resolver precedence distinguishes legacy absence from explicit configuration', function (): void {
    $request = Request::create('/');
    expect(LoggedInResolverFactory::resolve($this->app))->toBeInstanceOf(DefaultLoggedInResolver::class)
        ->and(LoggedInState::of($this->app, $request))->toBeFalse();

    $botect = config('botect');
    unset($botect['logged_in']);
    config(['botect' => $botect]);
    expect(LoggedInResolverFactory::resolve($this->app))->toBeInstanceOf(DefaultLoggedInResolver::class)
        ->and(LoggedInState::of($this->app, $request))->toBeFalse();

    $this->app->instance(LoggedInResolver::class, new AlwaysLoggedInResolver);
    expect(LoggedInResolverFactory::resolve($this->app))->toBeInstanceOf(AlwaysLoggedInResolver::class);

    config(['botect.logged_in.resolver' => null]);
    expect(LoggedInResolverFactory::resolve($this->app))->toBeNull();

    config(['botect.logged_in.resolver' => AlwaysLoggedInResolver::class]);
    expect(LoggedInResolverFactory::resolve($this->app))->toBeInstanceOf(AlwaysLoggedInResolver::class);
});

test('invalid login resolver settings fail factory resolution but requests fail open', function (): void {
    config(['botect.logged_in.resolver' => stdClass::class]);

    expect(fn () => LoggedInResolverFactory::resolve($this->app))
        ->toThrow(InvalidArgumentException::class, LoggedInResolver::class)
        ->and(LoggedInState::of($this->app, Request::create('/')))->toBeNull();
});

test('provider refuses an invalid login resolver when automatic reporting is enabled', function (): void {
    config([
        'botect.server_ingest_enabled' => true,
        'botect.tracking.enabled' => true,
        'botect.logged_in.resolver' => stdClass::class,
    ]);

    expect(fn () => (new BotectServiceProvider($this->app))->boot($this->app->make(Router::class)))
        ->toThrow(InvalidArgumentException::class, LoggedInResolver::class);
});

test('tracking skips JSON, HEAD, exclusions and disabled configurations', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true, 'botect.tracking.except' => ['excluded']]);
    Route::get('/json', fn () => response()->json(['ok' => true]))->middleware('botect.track');
    Route::get('/html', fn () => response('<html><head></head></html>'))->middleware('botect.track');
    Route::get('/excluded', fn () => response('<html><head></head></html>'))->middleware('botect.track');
    $this->get('/json')->assertOk();
    $this->head('/html')->assertOk();
    $this->get('/excluded')->assertDontSee('data-botect-sdk', false);
    config(['botect.server_ingest_enabled' => false]);
    $this->get('/html')->assertDontSee('data-botect-sdk', false);
    expect($this->dispatcher->deliveries)->toBe([]);
});

test('report-only POST overrides exclusions and reports JSON without changing the response', function (int $status): void {
    config([
        'botect.server_ingest_enabled' => true,
        'botect.tracking.enabled' => true,
        'botect.tracking.except' => ['song/*'],
        'botect.tracking.report_only' => ['song/*/lyrics'],
        'botect.logged_in.resolver' => AlwaysLoggedInResolver::class,
    ]);
    $original = response()->json(['lyrics' => 'example'], $status, [
        'Cache-Control' => 'public, max-age=60',
        'Content-Length' => '20',
        'ETag' => 'lyrics-v1',
        'Last-Modified' => 'Sat, 28 Nov 2026 12:00:00 GMT',
    ])->cookie('application-cookie', 'kept');
    $headers = $original->headers->all();
    $body = $original->getContent();
    Route::post('/song/example/lyrics', fn () => $original)->middleware('botect.track');

    $response = $this->postJson('/song/example/lyrics', [], ['Accept-Language' => 'en-US,en;q=0.9', 'User-Agent' => 'Mozilla/5.0 (Macintosh)']);

    expect($response->baseResponse)->toBe($original)
        ->and($response->getContent())->toBe($body)
        ->and($response->headers->all())->toBe($headers)
        ->and($response->status())->toBe($status)
        ->and($this->transport->requests)->toBe([]);
    $reports = $this->dispatcher->forOperation(Operation::RecordPage);
    expect($reports)->toHaveCount(1)
        ->and($reports[0]->payload['method'])->toBe('POST')
        ->and($reports[0]->payload['languages'])->toBe(['en-us', 'en'])
        ->and($reports[0]->payload['user_agent'])->toBe('Mozilla/5.0 (Macintosh)')
        ->and($reports[0]->payload['header_names'])->toContain('accept-language')
        ->and($reports[0]->payload['path_hash'])->toBe(hash_hmac('sha256', '/song/example/lyrics', 'sk_test_secret'))
        ->and($reports[0]->payload['logged_in'])->toBeTrue()
        ->and($reports[0]->payload['duration_ms'])->toBeGreaterThanOrEqual(0);
})->with([200, 403, 429, 500]);

test('report-only preserves HTML and streamed responses and uses the resolved client IP', function (bool $streamed): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true, 'botect.tracking.report_only' => ['report']]);
    $request = Request::create('/report', 'POST');
    $request->attributes->set('botect.client_ip', '203.0.113.7');
    $response = $streamed
        ? response()->stream(fn () => print 'stream')
        : response('<html><head></head><body>original</body></html>');
    $headers = $response->headers->all();
    $content = $response->getContent();

    expect(app(TrackPage::class)->handle($request, fn () => $response))->toBe($response)
        ->and($response->headers->all())->toBe($headers)
        ->and($response->getContent())->toBe($content)
        ->and($this->dispatcher->deliveries)->toHaveCount(1)
        ->and($this->dispatcher->deliveries[0]->payload['observed_ip'])->toBe('203.0.113.7');
})->with([false, true]);

test('report-only respects internal exclusions and enable switches', function (string $path, string $disabled): void {
    config([
        'botect.server_ingest_enabled' => true,
        'botect.tracking.enabled' => true,
        'botect.tracking.report_only' => ['*'],
        'botect.ingest_path' => '/internal/events',
        'botect.enforcement.farm_signatures.path' => '/internal/challenge',
    ]);
    if ($disabled !== '') {
        config([$disabled => false]);
    }
    $response = response()->json(['ok' => true]);
    expect(app(TrackPage::class)->handle(Request::create($path, 'POST'), fn () => $response))->toBe($response)
        ->and($this->dispatcher->deliveries)->toBe([]);
})->with([
    ['/report', 'botect.tracking.enabled'],
    ['/report', 'botect.server_ingest_enabled'],
    ['/internal/events', ''],
    ['/internal/challenge', ''],
]);

test('report-only does not change GET tracking or enable unmatched POST requests', function (): void {
    config([
        'botect.server_ingest_enabled' => true,
        'botect.tracking.enabled' => true,
        'botect.tracking.report_only' => ['song/*'],
        'botect.tracking.except' => ['song/excluded'],
    ]);
    Route::get('/song/excluded', fn () => response('<html><head></head></html>'))->middleware('botect.track');
    Route::get('/song/html', fn () => response('<html><head></head></html>'))->middleware('botect.track');
    Route::get('/song/json', fn () => response()->json(['ok' => true]))->middleware('botect.track');
    Route::post('/other', fn () => response()->json(['ok' => true]))->middleware('botect.track');
    $this->get('/song/excluded')->assertDontSee('data-botect-sdk', false);
    $this->get('/song/json')->assertOk();
    $this->postJson('/other')->assertOk();
    $this->get('/song/html', ['X-Botect-Session' => 'browser_session'])->assertSee('data-botect-sdk', false);
    expect($this->dispatcher->deliveries)->toHaveCount(1)
        ->and($this->dispatcher->deliveries[0]->sessionToken)->not->toBe('browser_session');
});

test('report-only uses valid browser session headers and falls back to cookies for invalid headers', function (?string $header, bool $valid): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true, 'botect.tracking.report_only' => ['report']]);
    $sdk = app(Botect::class);
    $cookiePage = $sdk->page();
    $request = Request::create('/report', 'POST', cookies: [config('botect.cookie_name') => $sdk->sessionCookie($cookiePage)]);
    if ($header !== null) {
        $request->headers->set('X-Botect-Session', $header);
    }
    app(TrackPage::class)->handle($request, fn () => response()->json(['ok' => true]));
    $report = $this->dispatcher->deliveries[0];
    expect($report->sessionToken)->toBe($valid ? $header : $cookiePage->sessionToken)
        ->and($report->payload['session_token'])->toBe($report->sessionToken)
        ->and($report->payload['had_session_cookie'])->toBeTrue()
        ->and($request->attributes->get('botect.session_token'))->toBe($report->sessionToken);
})->with([
    ['browser_session-123', true], [null, false], ['', false], ['invalid token!', false], [str_repeat('a', 129), false],
]);

test('report-only cookieless requests mint fresh sessions or reuse a valid browser header', function (?string $header): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true, 'botect.tracking.report_only' => ['report']]);
    foreach ([1, 2] as $attempt) {
        $request = Request::create('/report', 'POST');
        if ($header !== null) {
            $request->headers->set('X-Botect-Session', $header);
        }
        app(TrackPage::class)->handle($request, fn () => response()->json(['ok' => true]));
    }
    [$first, $second] = $this->dispatcher->deliveries;
    expect($first->payload['page_id'])->not->toBe($second->payload['page_id'])
        ->and($first->payload['had_session_cookie'])->toBeFalse()
        ->and($second->payload['had_session_cookie'])->toBeFalse();
    if ($header === 'browser_session') {
        expect($first->sessionToken)->toBe($header)->and($second->sessionToken)->toBe($header);
    } else {
        expect($first->sessionToken)->not->toBe($second->sessionToken);
    }
})->with([null, 'invalid token!', 'browser_session']);

test('report-only reuses an existing page and respects the duplicate report guard', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true, 'botect.tracking.report_only' => ['report']]);
    $page = app(Botect::class)->page();
    $request = Request::create('/report', 'POST');
    $request->attributes->set('botect.page', $page);
    app(TrackPage::class)->handle($request, function (Request $request) use ($page) {
        expect($request->attributes->get('botect.page'))->toBe($page);
        $request->attributes->set('botect.page_reported', true);
        $request->attributes->set('botect.denied', true);

        return response()->json(['denied' => true], 403);
    });
    expect($this->dispatcher->deliveries)->toBe([]);
});

test('report-only preserves host exceptions and fails open on reporting failures', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true, 'botect.tracking.report_only' => ['report']]);
    expect(fn () => app(TrackPage::class)->handle(Request::create('/report', 'POST'), fn () => throw new RuntimeException('Host failure')))
        ->toThrow(RuntimeException::class, 'Host failure');
    $this->app->instance(Dispatcher::class, new class implements Dispatcher
    {
        public function dispatch(Delivery $delivery): bool
        {
            throw new RuntimeException('Reporting failure');
        }
    });
    $this->app->forgetInstance(Botect::class);
    $response = response()->json(['ok' => true]);
    expect(app(TrackPage::class)->handle(Request::create('/report', 'POST'), fn () => $response))->toBe($response);
});

test('tracking does not duplicate a manually rendered collector', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    Route::get('/page', fn () => response(Blade::render('<html><head>@botect</head></html>')))->middleware('botect.track');
    $response = $this->get('/page');
    expect(substr_count($response->getContent(), 'data-botect-sdk'))->toBe(1);
});

test('SDK storage failures never swallow host application exceptions', function (): void {
    $this->withoutExceptionHandling();
    config(['botect.site_key' => '', 'botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    Route::get('/broken', fn () => throw new RuntimeException('Host application failed'))->middleware('botect.track');
    expect(fn () => $this->get('/broken'))->toThrow(RuntimeException::class, 'Host application failed');
});

test('proxy validates tokens and JSON before queuing and rejects foreign origins', function (): void {
    config(['botect.server_ingest_enabled' => true]);
    Route::post('/collect', IngestController::class);
    $page = $this->app->make(Botect::class)->page();
    $body = ['events' => [['request_id' => 'event_1', 'type' => 'js_probe', 'received_at' => '2026-09-08T00:00:00Z', 'payload' => ['js_passed' => true]]]];
    $this->postJson('/collect?page_token='.urlencode($page->token), $body)->assertAccepted()->assertJson(['queued' => true]);
    $this->postJson('/collect?page_token=bad', $body)->assertUnprocessable();
    $this->postJson('/collect?page_token='.urlencode($page->token), $body, ['Origin' => 'https://evil.example'])->assertForbidden();
    $this->postJson('/collect?page_token='.urlencode($page->token), ['secret' => 'value'])->assertUnprocessable();
    expect($this->dispatcher->deliveries)->toHaveCount(1)->and($this->transport->requests)->toBe([]);
});

test('proxy forwards only the login state signed into the page token', function (): void {
    config(['botect.server_ingest_enabled' => true]);
    Route::post('/collect', IngestController::class);
    $body = ['events' => [['request_id' => 'event_1', 'type' => 'js_probe', 'received_at' => '2026-09-08T00:00:00Z', 'payload' => ['js_passed' => true]]]];

    foreach ([true, false, null] as $loggedIn) {
        $page = $this->app->make(Botect::class)->page(loggedIn: $loggedIn);
        $this->postJson('/collect?page_token='.urlencode($page->token), $body)->assertAccepted();
        $payload = $this->dispatcher->forOperation(Operation::ForwardEvents)[array_key_last($this->dispatcher->forOperation(Operation::ForwardEvents))]->payload;
        if ($loggedIn === null) {
            expect($payload)->not->toHaveKey('logged_in');
        } else {
            expect($payload['logged_in'])->toBe($loggedIn);
        }
    }

    $page = $this->app->make(Botect::class)->page(loggedIn: true);
    $this->postJson('/collect?page_token='.urlencode($page->token), ['logged_in' => false] + $body)->assertUnprocessable();
});

test('proxy rejects a cached page token sent with another visitor\'s cookie and warns once per page', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    $this->app->instance(LoggerInterface::class, $logger = new FakeLogger);
    Route::get('/cookie-page', fn () => response('<html><head></head><body>ok</body></html>'))->middleware(['web', 'botect.track']);
    Route::post('/collect', IngestController::class);
    $body = ['events' => [['request_id' => 'e1', 'type' => 'js_probe', 'received_at' => '2026-09-08T00:00:00Z', 'payload' => ['js_passed' => true]]]];
    // A tracked visit as seen by the browser: the token in the page and the encrypted cookie.
    $visit = function (?string $cookie = null): array {
        $this->unencryptedCookies = $cookie === null ? [] : ['botect_server_session' => $cookie];
        $response = $this->get('/cookie-page')->assertOk();
        preg_match('/page_token=([^"&]+)/', $response->getContent(), $match);
        $jar = collect($response->headers->getCookies())->first(fn ($c): bool => $c->getName() === 'botect_server_session');

        return ['token' => urldecode($match[1]), 'cookie' => $jar->getValue()];
    };
    $post = function (string $token, ?string $cookie, array $headers = []) use ($body) {
        $this->unencryptedCookies = $cookie === null ? [] : ['botect_server_session' => $cookie];

        // JSON test requests carry no cookies unless credentials are opted in.
        return $this->withCredentials()->postJson('/collect?page_token='.urlencode($token), $body, $headers);
    };
    $a = $visit();
    $b = $visit();

    // The cached-page shape: A's token in the page, B's cookie in the browser.
    $rejected = $post($a['token'], $b['cookie'], ['Referer' => 'http://localhost/cookie-page?secret=x'])
        ->assertStatus(409)->assertJson(['error' => 'Page token belongs to another session']);
    expect($rejected->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->dispatcher->forOperation(Operation::ForwardEvents))->toBe([])
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0][0])->toBe('warning')
        ->and($logger->records[0][2]['page_id'])->toMatch('/^[a-f0-9]{32}$/')
        ->and($logger->records[0][2]['path'])->toBe('/cookie-page')
        ->and(json_encode($logger->records[0]))->not->toContain('sess_', 'secret');
    $post($a['token'], $b['cookie'])->assertStatus(409);
    expect($logger->records)->toHaveCount(1);

    // The visitor the token was minted for is still accepted.
    $post($a['token'], $a['cookie'])->assertAccepted();
    $forwarded = $this->dispatcher->forOperation(Operation::ForwardEvents);
    expect($forwarded)->toHaveCount(1)
        ->and($forwarded[0]->sessionToken)->toBe($this->dispatcher->forOperation(Operation::RecordPage)[0]->payload['session_token']);

    // A new token for the same session is a new page: the throttle is per token.
    $again = $visit($a['cookie']);
    $post($again['token'], $b['cookie'])->assertStatus(409);
    expect($logger->records)->toHaveCount(2);
});

test('proxy fails open on absent, tampered, or undecryptable cookies', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    $this->app->instance(LoggerInterface::class, $logger = new FakeLogger);
    Route::get('/cookie-page', fn () => response('<html><head></head><body>ok</body></html>'))->middleware(['web', 'botect.track']);
    Route::post('/collect', IngestController::class);
    $body = ['events' => [['request_id' => 'e1', 'type' => 'js_probe', 'received_at' => '2026-09-08T00:00:00Z', 'payload' => ['js_passed' => true]]]];
    $page = $this->get('/cookie-page')->assertOk();
    preg_match('/page_token=([^"&]+)/', $page->getContent(), $match);
    $token = urldecode($match[1]);
    $other = collect($this->get('/cookie-page')->headers->getCookies())->first(fn ($c): bool => $c->getName() === 'botect_server_session')->getValue();
    $encrypter = $this->app->make(Encrypter::class);
    $plainOther = CookieValuePrefix::remove($encrypter->decrypt($other, false));
    // A real cookie value encrypted for a DIFFERENT cookie name fails the prefix check.
    $wrongName = $encrypter->encrypt(CookieValuePrefix::create('other', $encrypter->getKey()).$plainOther, false);
    // Flip a byte inside the ciphertext; appending past the base64 padding would decode unchanged.
    $tampered = substr_replace($other, $other[20] === 'x' ? 'y' : 'x', 20, 1);
    foreach ([null, 'garbage', $tampered, $wrongName] as $cookie) {
        $this->unencryptedCookies = $cookie === null ? [] : ['botect_server_session' => $cookie];
        $this->withCredentials()->postJson('/collect?page_token='.urlencode($token), $body)->assertAccepted();
    }
    expect($this->dispatcher->forOperation(Operation::ForwardEvents))->toHaveCount(4)->and($logger->records)->toBe([]);
});

test('proxy compares a plain signed cookie when the application does not encrypt it', function (): void {
    // Global EncryptCookies, an excepted cookie, or no cookie encryption at all
    // hand the endpoint the plain signed value.
    config(['botect.server_ingest_enabled' => true]);
    $this->app->instance(LoggerInterface::class, $logger = new FakeLogger);
    Route::post('/collect', IngestController::class);
    $sdk = $this->app->make(Botect::class);
    $a = $sdk->page();
    $b = $sdk->page();
    $body = ['events' => [['request_id' => 'e1', 'type' => 'js_probe', 'received_at' => '2026-09-08T00:00:00Z', 'payload' => ['js_passed' => true]]]];
    $this->withCredentials()->withUnencryptedCookie('botect_server_session', $sdk->sessionCookie($b))->postJson('/collect?page_token='.urlencode($a->token), $body)->assertStatus(409);
    $this->withCredentials()->withUnencryptedCookie('botect_server_session', $sdk->sessionCookie($a))->postJson('/collect?page_token='.urlencode($a->token), $body)->assertAccepted();
    expect($this->dispatcher->forOperation(Operation::ForwardEvents))->toHaveCount(1)->and($logger->records)->toHaveCount(1);
});

test('proxy returns unavailable rather than claiming an unqueued batch succeeded', function (): void {
    config(['botect.server_ingest_enabled' => true]);
    $this->dispatcher->accept = false;
    Route::post('/collect', IngestController::class);
    $page = $this->app->make(Botect::class)->page();
    $this->postJson('/collect?page_token='.urlencode($page->token), ['events' => [['request_id' => 'e1', 'type' => 'page', 'received_at' => '2026-09-08T00:00:00Z', 'payload' => []]]])->assertServiceUnavailable()->assertJson(['queued' => false]);
});

test('queue adapter refuses sync execution and dispatches real async jobs', function (): void {
    Bus::fake();
    $dispatcher = $this->app->make(QueueDispatcher::class);
    $delivery = Delivery::make(Operation::AssertLoggedIn, 'sess_test');
    expect($dispatcher->dispatch($delivery))->toBeFalse();
    Bus::assertNothingDispatched();
    config(['botect.queue_connection' => 'redis', 'queue.connections.redis.driver' => 'redis']);
    expect($dispatcher->dispatch($delivery))->toBeTrue();
    Bus::assertDispatched(DeliverJob::class, fn (DeliverJob $job): bool => $job->queue === null && $job->connection === 'redis');
});

test('enforcement fails open on cache misses and enforces cached verdicts only', function (): void {
    config(['botect.enforcement.enabled' => true]);
    Route::get('/checkout', fn () => 'ok')->middleware('botect.enforce');
    $sdk = $this->app->make(Botect::class);
    $page = $sdk->page();
    $cookie = $sdk->sessionCookie($page);
    $this->withUnencryptedCookie('botect_server_session', $cookie)->get('/checkout')->assertOk();
    expect($this->dispatcher->deliveries)->toHaveCount(1)
        ->and($this->dispatcher->deliveries[0]->payload['logged_in'])->toBeFalse();
    $this->transport->result = new Response(200, '{"verdict":"definite","score":1,"action":"block","detection_ids":[],"reason":"automation"}');
    $sdk->deliver($this->dispatcher->deliveries[0]);
    $this->withUnencryptedCookie('botect_server_session', $cookie)->get('/checkout')->assertForbidden();
    expect($this->transport->requests)->toHaveCount(1);
});

test('custom challenge handler can connect a customer challenge flow', function (): void {
    config(['botect.enforcement.enabled' => true]);
    $this->app->instance(VerdictHandler::class, new class implements VerdictHandler
    {
        public function handle(Request $request, Verdict $verdict): ?HttpResponse
        {
            return $verdict->action === 'challenge' ? redirect('/challenge') : null;
        }
    });
    Route::get('/checkout', fn () => 'ok')->middleware('botect.enforce');
    $sdk = $this->app->make(Botect::class);
    $page = $sdk->page();
    $sdk->verdict($page->sessionToken, ['path' => '/checkout'], false);
    $this->transport->result = new Response(200, '{"verdict":"likely_automated","score":10,"action":"challenge","detection_ids":[],"reason":"challenge"}');
    $sdk->deliver($this->dispatcher->deliveries[0]);
    $this->withUnencryptedCookie('botect_server_session', $sdk->sessionCookie($page))->get('/checkout')->assertRedirect('/challenge');
});

test('job serialization contains no credentials and handles the login mint race', function (): void {
    $sdk = $this->app->make(Botect::class);
    $sdk->loggedIn('sess_test');
    $job = new DeliverJob($this->dispatcher->deliveries[0]);
    expect(serialize($job))->not->toContain('sk_test_secret', 'pk_test');
    $this->transport->result = new Response(404, '{"code":"UNKNOWN_SESSION"}');
    expect(fn () => $job->handle($sdk))->toThrow(DeliveryException::class);
});

test('facade fake captures deliveries without real network or queue work', function (): void {
    $fake = \Botect\Laravel\Facades\Botect::fake();
    expect(\Botect\Laravel\Facades\Botect::loggedIn('sess_test'))->toBeTrue()
        ->and($fake->forOperation(Operation::AssertLoggedIn))->toHaveCount(1)
        ->and($this->transport->requests)->toBe([]);
});

test('Laravel transport failures name their cause', function (): void {
    Http::fake(['*' => Http::failedConnection()]);
    $this->app->instance(HttpTransport::class, $this->app->make(LaravelHttpTransport::class));
    $sdk = $this->app->make(Botect::class);
    $sdk->loggedIn('sess_cause');
    try {
        $sdk->deliver($this->dispatcher->deliveries[0]);
        $this->fail('The delivery should have failed.');
    } catch (DeliveryException $exception) {
        expect($exception->retryable)->toBeTrue()
            ->and($exception->getPrevious())->toBeInstanceOf(ConnectionException::class)
            ->and($exception->getMessage())->toContain('Cause: ')
            ->and($exception->getMessage())->not->toContain('sess_cause');
    }
});

test('Laravel transport respects Http fakes and keeps login bodies empty', function (): void {
    Http::preventStrayRequests();
    Http::fake(['api.botect.ai/*' => Http::response(['logged_in' => true, 'asserted_at' => '2026-09-08T00:00:00Z'])]);
    $transport = $this->app->make(LaravelHttpTransport::class);
    (new ApiClient($this->app->make(Configuration::class), $transport))->loggedIn('sess_test');
    Http::assertSent(fn (Illuminate\Http\Client\Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.botect.ai/v1/sessions/sess_test/logged-in'
        && $request->body() === ''
        && $request->hasHeader('Authorization', 'Bearer sk_test_secret'));
});

test('Laravel queue deduplicates concurrent requests for the same verdict', function (): void {
    Bus::fake();
    config(['botect.queue_connection' => 'redis', 'queue.connections.redis.driver' => 'redis']);
    $dispatcher = $this->app->make(QueueDispatcher::class);
    $delivery = Delivery::make(Operation::RefreshVerdict, 'sess_test', [], 'same-cache-key');
    expect($dispatcher->dispatch($delivery))->toBeTrue()->and($dispatcher->dispatch($delivery))->toBeTrue();
    Bus::assertDispatchedTimes(DeliverJob::class, 1);
});

test('provider registers the gated ingest route outside the web middleware group', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.ingest_path' => '/custom/ingest']);
    $router = $this->app->make(Router::class);
    (new BotectServiceProvider($this->app))->boot($router);
    $router->getRoutes()->refreshNameLookups();
    $route = $router->getRoutes()->getByName('botect.ingest');
    expect($route->uri())->toBe('custom/ingest')->and($route->gatherMiddleware())->not->toContain('web');
    $this->postJson('/custom/ingest?page_token=bad', [])->assertUnprocessable();
});

test('tracking survives a later provider re-syncing the HTTP kernel onto the router', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    $router = $this->app->make(Router::class);
    (new BotectServiceProvider($this->app))->boot($router);
    // Sanctum does exactly this from its own boot(), after ours in discovery
    // order. Every Kernel mutator that touches groups or priority copies the
    // Kernel's groups over the Router's, discarding anything pushed onto the
    // Router alone — silently, with no collector and no cookie.
    $this->app->make(HttpKernel::class)->prependToMiddlewarePriority('Tests\\LaterPackageMiddleware');
    expect($router->getMiddlewareGroups()['web'])->toContain(TrackPage::class);
    Route::get('/tracked-web-page', fn () => response('<html><head></head><body>ok</body></html>'))->middleware('web');
    $this->get('/tracked-web-page')->assertOk()->assertSee('data-botect-sdk', false);
});

test('tracking is registered once when the application already lists it in the web group', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    $kernel = $this->app->make(HttpKernel::class);
    $kernel->appendMiddlewareToGroup('web', TrackPage::class);
    (new BotectServiceProvider($this->app))->boot($this->app->make(Router::class));
    expect(array_count_values($kernel->getMiddlewareGroups()['web'])[TrackPage::class])->toBe(1);
});

test('an application without a web middleware group still boots with tracking enabled', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    $this->app->make(HttpKernel::class)->setMiddlewareGroups(['api' => []]);
    expect(fn () => (new BotectServiceProvider($this->app))->boot($this->app->make(Router::class)))->not->toThrow(Throwable::class);
});

test('manual scope leaves the web group alone and tracks only routes carrying botect.track', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true, 'botect.tracking.scope' => 'manual']);
    // Resolve the kernel first, as a real request does: the Router only
    // receives its groups when the kernel is constructed.
    $kernel = $this->app->make(HttpKernel::class);
    $router = $this->app->make(Router::class);
    (new BotectServiceProvider($this->app))->boot($router);
    expect($kernel->getMiddlewareGroups()['web'])->not->toContain(TrackPage::class)
        ->and($router->getMiddlewareGroups()['web'])->not->toContain(TrackPage::class);
    $html = '<html><head></head><body>ok</body></html>';
    Route::get('/cached-page', fn () => response($html))->middleware('web');
    Route::get('/tracked-page', fn () => response($html))->middleware(['web', 'botect.track']);
    $untracked = $this->get('/cached-page')->assertOk()->assertDontSee('data-botect-sdk', false);
    expect(collect($untracked->headers->getCookies())->map->getName()->all())->not->toContain('botect_server_session');
    $this->get('/tracked-page')->assertOk()->assertSee('data-botect-sdk', false);
    expect($this->dispatcher->forOperation(Operation::RecordPage))->toHaveCount(1);
});

test('an unknown tracking scope is refused when the provider boots', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true, 'botect.tracking.scope' => 'everywhere']);
    expect(fn () => (new BotectServiceProvider($this->app))->boot($this->app->make(Router::class)))
        ->toThrow(InvalidArgumentException::class, 'Unknown Botect tracking scope.');
});

test('a published configuration without tracking.scope keeps tracking on the web group', function (): void {
    // A config/botect.php published before the option existed replaces the
    // whole `tracking` array, so the key is absent rather than defaulted.
    config(['botect.server_ingest_enabled' => true, 'botect.tracking' => ['enabled' => true, 'inject_collector' => true, 'except' => []]]);
    expect(config('botect.tracking.scope'))->toBeNull();
    $router = $this->app->make(Router::class);
    (new BotectServiceProvider($this->app))->boot($router);
    expect($router->getMiddlewareGroups()['web'])->toContain(TrackPage::class);
});

test('Laravel maps lookup and delivery timeouts separately and jobs use the delivery limits', function (): void {
    config(['botect.connect_timeout_ms' => 300, 'botect.timeout_ms' => 900, 'botect.delivery_connect_timeout_ms' => 1500, 'botect.delivery_timeout_ms' => 6000]);
    $configuration = $this->app->make(Configuration::class);
    expect([$configuration->connectTimeoutMs, $configuration->timeoutMs, $configuration->deliveryConnectTimeoutMs, $configuration->deliveryTimeoutMs])->toBe([300, 900, 1500, 6000]);
    $this->transport->result = new Response(200, '{"logged_in":true,"asserted_at":"2026-09-08T00:00:00Z"}');
    (new DeliverJob(Delivery::make(Operation::AssertLoggedIn, 'sess_timeouts')))->handle($this->app->make(Botect::class));
    expect($this->transport->timeoutCalls)->toBe([[1500, 6000]])->and($this->transport->requests)->toHaveCount(1);
    expect($this->app->make(LaravelHttpTransport::class)->withTimeouts(1500, 6000))->toBeInstanceOf(LaravelHttpTransport::class);
});

test('encrypted Laravel web cookies survive the browser round trip', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    Route::get('/cookie-page', fn () => response('<html><head></head><body>ok</body></html>'))->middleware(['web', 'botect.track']);
    $first = $this->get('/cookie-page');
    $cookie = collect($first->headers->getCookies())->first(fn ($cookie): bool => $cookie->getName() === 'botect_server_session');
    expect($cookie)->not->toBeNull();
    $firstPayload = $this->dispatcher->forOperation(Operation::RecordPage)[0]->payload;
    $this->withUnencryptedCookie('botect_server_session', $cookie->getValue())->get('/cookie-page')->assertOk();
    $secondPayload = $this->dispatcher->forOperation(Operation::RecordPage)[1]->payload;
    expect($secondPayload['session_token'])->toBe($firstPayload['session_token'])
        ->and($secondPayload['had_session_cookie'])->toBeTrue()
        ->and($secondPayload['page_id'])->not->toBe($firstPayload['page_id']);
});

test('Laravel worker transport rejects oversized responses', function (): void {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(str_repeat('a', 262145))]);
    expect(fn () => $this->app->make(LaravelHttpTransport::class)->send('GET', 'https://api.botect.ai/v1/test', [], null))
        ->toThrow(DeliveryException::class);
});

test('Laravel worker processes queued writes and releases their unique lock', function (): void {
    createBotectTestQueue();
    $delivery = Delivery::make(Operation::AssertLoggedIn, 'sess_worker');
    $dispatcher = $this->app->make(QueueDispatcher::class);
    $this->transport->result = new Response(200, '{"logged_in":true,"asserted_at":"2026-09-08T00:00:00Z"}');
    expect($dispatcher->dispatch($delivery))->toBeTrue()->and($this->transport->requests)->toBe([]);
    expect(config('botect.queue_connection'))->toBeNull()->and(config('botect.queue'))->toBeNull()
        ->and(DB::table('jobs')->sole()->queue)->toBe('application-jobs');
    $this->artisan('queue:work', ['--once' => true, '--sleep' => 0])->assertSuccessful();
    expect($this->transport->requests)->toHaveCount(1);
    // After completion, the same unique key is available again.
    expect($dispatcher->dispatch($delivery))->toBeTrue()
        ->and(DB::table('jobs')->count())->toBe(1);
});

test('queue connection and queue name overrides work independently', function (?string $connection, ?string $queue, string $expectedConnection): void {
    Bus::fake();
    config([
        'queue.default' => 'database',
        'queue.connections.database.driver' => 'database',
        'queue.connections.redis.driver' => 'redis',
        'botect.queue_connection' => $connection,
        'botect.queue' => $queue,
    ]);
    $dispatcher = $this->app->make(QueueDispatcher::class);
    expect($dispatcher->dispatch(Delivery::make(Operation::AssertLoggedIn, 'sess_override')))->toBeTrue();
    Bus::assertDispatched(DeliverJob::class, fn (DeliverJob $job): bool => $job->connection === $expectedConnection && $job->queue === $queue);
})->with([
    'connection only' => ['redis', null, 'redis'],
    'queue only' => [null, 'custom-botect', 'database'],
    'both' => ['redis', 'custom-botect', 'redis'],
]);

test('the ingest adapter attributes events to the visitor request rather than the page token', function (): void {
    config(['botect.server_ingest_enabled' => true]);
    $sdk = app(Botect::class);
    $page = $sdk->page();
    $request = Request::create('/collect?page_token='.urlencode($page->token), 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.19', 'CONTENT_TYPE' => 'application/json'], json_encode([
        'events' => [['request_id' => 'event-1', 'type' => 'js_probe', 'received_at' => '2026-09-08T00:00:00Z', 'payload' => ['webdriver' => true]]],
    ]));
    $response = app(IngestController::class)($request);
    expect($response->getStatusCode())->toBe(202);
    expect($this->dispatcher->forOperation(Operation::ForwardEvents)[0]->payload['observed_ip'])->toBe('203.0.113.19');
});

test('auto client IP trusts a public request address and reports it as explicit', function (): void {
    config(['botect.server_ingest_enabled' => true]);
    $page = app(Botect::class)->page();
    $request = Request::create('/collect?page_token='.urlencode($page->token), 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.19', 'HTTP_CF_CONNECTING_IP' => '198.51.100.5', 'CONTENT_TYPE' => 'application/json'], json_encode([
        'events' => [['request_id' => 'event-1', 'type' => 'js_probe', 'received_at' => '2026-09-08T00:00:00Z', 'payload' => ['webdriver' => true]]],
    ]));
    expect(app(IngestController::class)($request)->getStatusCode())->toBe(202);
    $payload = $this->dispatcher->forOperation(Operation::ForwardEvents)[0]->payload;
    expect($payload['observed_ip'])->toBe('203.0.113.19')
        ->and($payload['observed_ip_source'])->toBe('request')
        ->and($payload['observed_ip_inferred'])->toBeFalse();
});

test('auto client IP guesses from an edge header behind an untrusted proxy, marks it inferred, and warns once', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    $logger = new FakeLogger;
    $this->app->instance(LoggerInterface::class, $logger);
    Route::get('/tracked', fn () => response('<html><head></head><body>ok</body></html>', 200, ['Content-Type' => 'text/html']))->middleware('botect.track');
    $server = ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '10.0.0.2', 'HTTP_CF_CONNECTING_IP' => '198.51.100.5, 172.16.0.1'];
    $this->call('GET', '/tracked', [], [], [], $server)->assertOk();
    $this->call('GET', '/tracked', [], [], [], $server)->assertOk();
    $hits = $this->dispatcher->forOperation(Operation::RecordPage);
    expect($hits)->toHaveCount(2)
        ->and($hits[0]->payload['observed_ip'])->toBe('198.51.100.5')
        ->and($hits[0]->payload['observed_ip_source'])->toBe('header')
        ->and($hits[0]->payload['observed_ip_inferred'])->toBeTrue();
    $warnings = array_values(array_filter($logger->records, fn (array $record): bool => str_contains($record[1], 'guessing the visitor IP')));
    expect($warnings)->toHaveCount(1)
        ->and($warnings[0][1])->toContain('BOTECT_CLIENT_IP', 'CF-Connecting-IP')
        ->and($warnings[0][2])->toBe(['request_ip' => '10.0.0.2', 'header' => 'CF-Connecting-IP']);
});

test('no address is sent when neither the request nor any edge header yields a public one', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    Route::get('/tracked', fn () => response('<html><head></head><body>ok</body></html>', 200, ['Content-Type' => 'text/html']))->middleware('botect.track');
    $this->call('GET', '/tracked', [], [], [], ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_REAL_IP' => '192.168.4.4'])->assertOk();
    expect($this->dispatcher->forOperation(Operation::RecordPage)[0]->payload)->not->toHaveKeys(['observed_ip', 'observed_ip_source', 'observed_ip_inferred']);
});

test('an explicit client_ip setting reports the header as explicit evidence', function (string $setting, array $server, ?string $expected): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true, 'botect.client_ip' => $setting]);
    $this->app->forgetInstance(ClientIpResolver::class);
    Route::get('/tracked', fn () => response('<html><head></head><body>ok</body></html>', 200, ['Content-Type' => 'text/html']))->middleware('botect.track');
    $this->call('GET', '/tracked', [], [], [], $server + ['REMOTE_ADDR' => '10.0.0.2'])->assertOk();
    $payload = $this->dispatcher->forOperation(Operation::RecordPage)[0]->payload;
    if ($expected === null) {
        expect($payload)->not->toHaveKey('observed_ip');
    } else {
        expect($payload['observed_ip'])->toBe($expected)
            ->and($payload['observed_ip_inferred'])->toBeFalse();
    }
})->with([
    'cloudflare' => ['cloudflare', ['HTTP_CF_CONNECTING_IP' => '198.51.100.5'], '198.51.100.5'],
    'cloudflare ignores other headers' => ['cloudflare', ['HTTP_TRUE_CLIENT_IP' => '198.51.100.5'], null],
    'named header' => ['header:True-Client-IP', ['HTTP_TRUE_CLIENT_IP' => '198.51.100.9'], '198.51.100.9'],
    'request never sends the private proxy address' => ['request', ['HTTP_CF_CONNECTING_IP' => '198.51.100.5'], null],
]);

test('a custom resolver class is used when named in client_ip', function (): void {
    $resolver = new class implements ClientIpResolver
    {
        public function resolve(Request $request): ?ClientIp
        {
            return ClientIp::fromString($request->header('X-App-Client'), ClientIp::SOURCE_RESOLVER);
        }
    };
    $this->app->instance($resolver::class, $resolver);
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true, 'botect.client_ip' => $resolver::class]);
    $this->app->forgetInstance(ClientIpResolver::class);
    Route::get('/tracked', fn () => response('<html><head></head><body>ok</body></html>', 200, ['Content-Type' => 'text/html']))->middleware('botect.track');
    $this->call('GET', '/tracked', [], [], [], ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_APP_CLIENT' => '198.51.100.77'])->assertOk();
    $payload = $this->dispatcher->forOperation(Operation::RecordPage)[0]->payload;
    expect($payload['observed_ip'])->toBe('198.51.100.77')->and($payload['observed_ip_source'])->toBe('resolver');
});

test('an unknown client_ip setting fails loudly instead of silently dropping addresses', function (): void {
    config(['botect.client_ip' => 'x-forwarded-for']);
    $this->app->forgetInstance(ClientIpResolver::class);
    expect(fn () => $this->app->make(ClientIpResolver::class))->toThrow(InvalidArgumentException::class, 'client_ip');
});

test('a failed delivery job logs why it failed', function (): void {
    $logger = new FakeLogger;
    $this->app->instance(LoggerInterface::class, $logger);
    $delivery = new Delivery(Operation::RecordPage, 'sess_'.str_repeat('a', 48), [], str_repeat('b', 64), time() - 7200);
    (new DeliverJob($delivery))->failed(DeliveryException::expired(7200, 3600));
    $record = $logger->records[0];
    expect($record[1])->toBe('Botect background delivery failed.')
        ->and($record[2]['operation'])->toBe('record_page')
        ->and($record[2]['exception'])->toBe(DeliveryException::class)
        ->and($record[2]['reason'])->toContain('expired')
        ->and($record[2]['retryable'])->toBeFalse()
        ->and($record[2]['age_seconds'])->toBeGreaterThanOrEqual(7200);
});

test('the middleware and ingest controller resolve the visitor IP even when wired without the provider binding', function (): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    $this->app->forgetInstance(ClientIpResolver::class);
    $this->app->offsetUnset(ClientIpResolver::class);
    expect($this->app->bound(ClientIpResolver::class))->toBeFalse();
    $request = Request::create('https://customer.test/welcome', 'GET', server: ['REMOTE_ADDR' => '203.0.113.30']);
    $response = (new TrackPage($this->app))->handle($request, fn () => response('<html><head></head><body>ok</body></html>', 200, ['Content-Type' => 'text/html']));
    expect($response->getStatusCode())->toBe(200)
        ->and($this->dispatcher->forOperation(Operation::RecordPage)[0]->payload['observed_ip'])->toBe('203.0.113.30');
});

test('a retryable delivery failure is released with backoff and reports nothing', function (int $attempt, int $delay): void {
    $logger = new FakeLogger;
    $this->app->instance(LoggerInterface::class, $logger);
    $this->transport->result = new Response(503, '');
    $job = (new DeliverJob(Delivery::make(Operation::AssertLoggedIn, 'sess_test')))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;

    $job->handle($this->app->make(Botect::class));

    $job->assertReleased($delay);
    $job->assertNotFailed();
    expect($logger->records)->toBe([]);
})->with([
    'first attempt' => [1, 2],
    'second attempt' => [2, 10],
    'third attempt' => [3, 30],
    'fourth attempt' => [4, 120],
]);

test('a retryable delivery failure on the last attempt fails the job once', function (): void {
    $this->transport->result = new Response(503, '');
    $job = (new DeliverJob(Delivery::make(Operation::AssertLoggedIn, 'sess_test')))->withFakeQueueInteractions();
    $job->job->attempts = $job->tries;

    $job->handle($this->app->make(Botect::class));

    $job->assertNotReleased();
    $job->assertFailedWith(DeliveryException::class);
    expect($job->job->failedWith->retryable)->toBeTrue()
        ->and($job->job->failedWith->status)->toBe(503);
});

test('a permanent delivery failure fails the job on its first attempt without a retry', function (): void {
    $this->transport->result = new Response(400, '{"code":"INVALID_PAYLOAD"}');
    $job = (new DeliverJob(Delivery::make(Operation::AssertLoggedIn, 'sess_test')))->withFakeQueueInteractions();

    $job->handle($this->app->make(Botect::class));

    $job->assertNotReleased();
    $job->assertFailedWith(DeliveryException::class);
    expect($job->job->failedWith->retryable)->toBeFalse();
});

test('422 job failures expose sanitized field names at warning level without retrying', function (): void {
    $logger = new FakeLogger;
    $this->app->instance(LoggerInterface::class, $logger);
    config(['botect.server_ingest_enabled' => true]);
    $this->transport->result = new Response(422, json_encode([
        'message' => 'secret top level', 'details' => [
            'events.0.sent_at' => ['secret value sess_private sk_secret'],
            "events.0.payload\nsecret" => ['other secret'], 'sk_private' => ['secret'],
        ],
    ], JSON_THROW_ON_ERROR));
    $job = (new DeliverJob(Delivery::make(Operation::ForwardEvents, 'sess_test', [])))->withFakeQueueInteractions();
    $job->handle($this->app->make(Botect::class));
    $job->assertNotReleased();
    $job->assertFailedWith(DeliveryException::class);
    $exception = $job->job->failedWith;
    expect($exception->retryable)->toBeFalse()->and($exception->status)->toBe(422);
    // Fake queue interactions record fail(); invoke the real final callback explicitly.
    $job->failed($exception);
    expect($logger->records)->toHaveCount(1)
        ->and($logger->records[0][0])->toBe('warning')
        ->and($logger->records[0][1])->toBe('Botect background delivery failed.')
        ->and($logger->records[0][2]['validation_fields'])->toBe(['events.0.sent_at'])
        ->and($logger->records[0][2]['reason'])->toContain('Invalid fields: events.0.sent_at.')
        ->and(json_encode($logger->records))->not->toContain('secret', 'sess_private', 'sk_private');
});

test('failed callbacks have empty validation fields for absent or unrelated exceptions', function (?Throwable $exception): void {
    $this->app->instance(LoggerInterface::class, $logger = new FakeLogger);
    (new DeliverJob(Delivery::make(Operation::AssertLoggedIn, 'sess_test')))->failed($exception);
    expect($logger->records[0][2]['validation_fields'])->toBe([]);
})->with([null, new RuntimeException('Unrelated'), new DeliveryException(true, 503)]);

test('ingest captures relay time before resolving the visitor address', function (): void {
    config(['botect.server_ingest_enabled' => true]);
    $resolver = new class implements ClientIpResolver
    {
        public ?DateTimeImmutable $resolvedAt = null;

        public function resolve(Request $request): ?ClientIp
        {
            $this->resolvedAt = new DateTimeImmutable;
            usleep(10000);

            return null;
        }
    };
    $this->app->instance(ClientIpResolver::class, $resolver);
    $page = app(Botect::class)->page();
    $request = Request::create('/collect?page_token='.urlencode($page->token), 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
        'events' => [
            ['request_id' => 'e1', 'type' => 'page', 'received_at' => '2026-01-01T00:00:00Z'],
            ['request_id' => 'e2', 'type' => 'page', 'sent_at' => '2026-01-01T00:00:01Z'],
        ],
    ], JSON_THROW_ON_ERROR));
    $before = new DateTimeImmutable;
    expect(app(IngestController::class)($request)->getStatusCode())->toBe(202);
    $events = $this->dispatcher->forOperation(Operation::ForwardEvents)[0]->payload['events'];
    $relay = new DateTimeImmutable($events[0]['relayed_at']);
    expect($relay >= $before && $relay <= $resolver->resolvedAt)->toBeTrue()
        ->and($events[0]['relayed_at'])->toMatch('/\.\d{6}Z$/D')
        ->and($events[1]['relayed_at'])->toBe($events[0]['relayed_at'])
        ->and($events[0]['sent_at'])->toBe('2026-01-01T00:00:00Z')
        ->and($this->transport->requests)->toBe([]);
});

test('serialized event jobs deliver legacy and stamped payloads unchanged across retries', function (bool $legacy): void {
    config(['botect.server_ingest_enabled' => true]);
    $sdk = app(Botect::class);
    $page = $sdk->page();
    $sdk->forwardEvents($page->token, ['events' => [
        ['request_id' => 'e1', 'type' => 'page', 'received_at' => '2026-01-01T00:00:00.123Z'],
    ]], relayedAt: new DateTimeImmutable('2026-10-25T12:00:00.123456Z'));
    $delivery = $this->dispatcher->deliveries[0];
    if ($legacy) {
        $payload = $delivery->payload;
        $payload['events'][0] = ['request_id' => 'e1', 'type' => 'page', 'received_at' => '2026-01-01T00:00:00.123Z', 'payload' => []];
        $delivery = new Delivery($delivery->operation, $delivery->sessionToken, $payload, $delivery->id, $delivery->createdAt);
    }
    $job = unserialize(serialize(new DeliverJob($delivery)));
    expect($job->delivery->toArray())->toBe($delivery->toArray());
    $job->withFakeQueueInteractions();
    $this->transport->result = new Response(503, '');
    $job->handle($sdk);
    $job->assertReleased(2);
    $job = unserialize(serialize(new DeliverJob($job->delivery)));
    $this->transport->result = new Response(204, '');
    $job->handle($sdk);
    expect($job->delivery->toArray())->toBe($delivery->toArray())
        ->and($this->transport->requests)->toHaveCount(2);
    foreach ($this->transport->requests as $request) {
        expect(json_decode($request['body'], true, 32, JSON_THROW_ON_ERROR))->toBe($delivery->payload)
            ->and($request['headers']['Idempotency-Key'])->toBe($delivery->id);
    }
})->with(['v0.1.7' => true, 'stamped' => false]);

test('Laravel farm-signature response allowance is isolated from ordinary API calls', function (): void {
    Http::preventStrayRequests();
    $body = '{"padding":"'.str_repeat('x', 300000).'"}';
    Http::fake(['*' => Http::response($body)]);
    $transport = $this->app->make(LaravelHttpTransport::class);
    $client = new ApiClient($this->app->make(Configuration::class), $transport);
    expect($client->farmSignatureList()['padding'])->toHaveLength(300000);
    expect(fn () => $transport->send('GET', 'https://api.botect.ai/v1/test', [], null))->toThrow(DeliveryException::class);
    $retimed = $transport->withResponseLimit(1048576)->withTimeouts(1000, 5000);
    expect($retimed->send('GET', 'https://api.botect.ai/v1/test', [], null)->body)->toBe($body);
});

function createBotectTestQueue(): void
{
    config(['queue.default' => 'database', 'queue.connections.database.queue' => 'application-jobs', 'queue.connections.database.driver' => 'database', 'queue.connections.database.connection' => 'testing', 'queue.connections.database.table' => 'jobs']);
    Schema::create('jobs', function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
}

test('signed tracking captures original fields once and binds the rendered event without evidence', function (): void {
    config(['botect.web_bot_auth.hosts' => ['site.test'], 'botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    Route::post('/collect', IngestController::class);
    Route::get('/signed', function (Request $request) {
        $request->headers->set('Accept-Language', 'changed');
        $request->headers->remove('Signature');
        $request->headers->set('Host', 'other.test');

        return response('<html><head></head></html>');
    })->middleware('botect.track');
    $response = $this->get('https://site.test:8443/signed', [
        'Signature' => 'sig2=:YQ==:',
        'Signature-Agent' => '"https://you.com"',
        'Signature-Input' => 'sig2=("@authority" "signature-agent" "accept-language");tag="web-bot-auth"',
        'Accept-Language' => 'en-US, fr;q=0.7',
        'X-Forwarded-Host' => 'untrusted.test',
    ])->assertOk();
    $pages = $this->dispatcher->forOperation(Operation::RecordPage);
    expect($pages)->toHaveCount(1);
    $page = $pages[0]->payload;
    expect($page['web_bot_auth']['authority'])->toBe('site.test:8443')
        ->and($page['web_bot_auth']['components'])->toBe(['accept-language' => 'en-US, fr;q=0.7'])
        ->and($response->getContent())->not->toContain('sig2', 'web_bot_auth');
    expect(preg_match('/page_token=([^"]+)/', $response->getContent(), $matches))->toBe(1);
    $this->postJson('/collect?page_token='.$matches[1], ['events' => [
        ['request_id' => 'event_1', 'type' => 'page', 'received_at' => '2026-09-08T00:00:00Z'],
    ]])->assertAccepted();
    $event = $this->dispatcher->forOperation(Operation::ForwardEvents)[0]->payload;
    expect($event['page_id'])->toBe($page['page_id'])
        ->and($event['session_token'])->toBe($page['session_token'])
        ->and(json_encode($event))->not->toContain('web_bot_auth', 'sig2');
});

test('signed tracking uses the original HTTPS authority behind a trusted proxy', function (string $port, ?string $authority, string $internal, string $forwarded, string $remote): void {
    config(['botect.web_bot_auth.hosts' => ['site.test'], 'botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    Route::get('/signed', fn () => response('<html><head></head></html>'))->middleware('botect.track');
    $proxies = Request::getTrustedProxies();
    $headers = Request::getTrustedHeaderSet();

    try {
        $this->withoutMiddleware(TrustProxies::class);
        Request::setTrustedProxies(['10.0.0.2'], Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT);
        $this->withServerVariables(['REMOTE_ADDR' => $remote])->get(($remote === '10.0.0.2' ? 'http' : 'https')."://{$internal}/signed", [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => $forwarded,
            'X-Forwarded-Port' => $port,
            'Signature' => 'sig2=:YQ==:',
            'Signature-Agent' => '"https://you.com"',
            'Signature-Input' => 'sig2=("@authority" "signature-agent");tag="web-bot-auth"',
        ])->assertOk();

        $pages = $this->dispatcher->forOperation(Operation::RecordPage);
        expect($pages)->toHaveCount(1);
        if ($authority === null) {
            expect($pages[0]->payload)->not->toHaveKey('web_bot_auth');
        } else {
            expect($pages[0]->payload['web_bot_auth']['authority'])->toBe($authority);
        }
    } finally {
        Request::setTrustedProxies($proxies, $headers);
    }
})->with([
    ['443', 'site.test', 'internal.test:8080', 'site.test', '10.0.0.2'],
    ['8443', 'site.test:8443', 'internal.test:8080', 'site.test', '10.0.0.2'],
    ['443', null, 'site.test', 'foreign.test', '10.0.0.2'],
    ['8443', 'site.test', 'site.test', 'foreign.test', '10.0.0.3'],
]);

test('database queue worker transmits signed page components as a JSON object', function (bool $extra, string $host): void {
    config(['botect.web_bot_auth.hosts' => ['site.test'], 'botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    createBotectTestQueue();
    $this->app->instance(Dispatcher::class, $this->app->make(QueueDispatcher::class));
    $this->transport->result = new Response(204, '');
    Route::get('/queued', fn () => response('<html><head></head></html>'))->middleware('botect.track');
    $headers = [
        'Signature' => 'sig2=:YQ==:',
        'Signature-Agent' => '"https://you.com"',
        'Signature-Input' => 'sig2=("@authority" "signature-agent"'.($extra ? ' "accept"' : '').');tag="web-bot-auth"',
        'Accept' => 'text/html',
    ];
    $this->get("https://{$host}/queued", $headers)->assertOk();
    expect(DB::table('jobs')->count())->toBe(1)->and($this->transport->requests)->toBe([]);
    config(['botect.web_bot_auth.hosts' => ['foreign.test']]);
    $this->artisan('queue:work', ['--once' => true, '--sleep' => 0])->assertSuccessful();
    $body = json_decode($this->transport->requests[0]['body'], false, 32, JSON_THROW_ON_ERROR);
    if ($host === 'foreign.test') {
        expect($body->method)->toBe('GET')->and(property_exists($body, 'web_bot_auth'))->toBeFalse();

        return;
    }
    $auth = $body->web_bot_auth;
    expect($auth->components)->toBeInstanceOf(stdClass::class)
        ->and((array) $auth->components)->toBe($extra ? ['accept' => 'text/html'] : [])
        ->and($auth->signature_input)->toBe($headers['Signature-Input'])
        ->and($auth->signature)->toBe($headers['Signature'])
        ->and($auth->signature_agent)->toBe($headers['Signature-Agent'])
        ->and($auth->authority)->toBe('site.test');
})->with([[true, 'site.test'], [false, 'site.test'], [false, 'foreign.test']]);

test('malformed or ambiguous evidence still delivers the ordinary tracked page', function (string $input): void {
    config(['botect.web_bot_auth.hosts' => ['site.test'], 'botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    $request = Request::create('https://site.test/page');
    $request->headers->add([
        'Signature' => 'sig2=:YQ==:',
        'Signature-Agent' => '"https://you.com"',
        'Signature-Input' => $input,
        'Accept' => ['text/html', 'text/plain'],
        'Authorization' => 'private',
    ]);
    (new TrackPage($this->app))->handle($request, fn () => response('<html><head></head></html>', 200, ['Content-Type' => 'text/html']));
    $pages = $this->dispatcher->forOperation(Operation::RecordPage);
    expect($pages)->toHaveCount(1)
        ->and($pages[0]->payload)->not->toHaveKey('web_bot_auth')
        ->and(json_encode($pages[0]->payload))->not->toContain('sig2', 'private');
})->with(['sig2=(', 'sig2=("@authority" "signature-agent" "accept");tag="web-bot-auth"', 'sig2=("@authority" "signature-agent" "authorization");tag="web-bot-auth"']);

test('signed page defaults to the current absolute application URL host only', function (mixed $url, string $host, bool $allowed): void {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true, 'app.url' => $url]);
    Route::get('/signed', fn () => response('<html><head></head></html>'))->middleware('botect.track');
    $this->get("https://{$host}/signed", [
        'Signature' => 'sig2=:YQ==:',
        'Signature-Agent' => '"https://you.com"',
        'Signature-Input' => 'sig2=("@authority" "signature-agent");tag="web-bot-auth"',
    ])->assertOk();

    $pages = $this->dispatcher->forOperation(Operation::RecordPage);
    expect($pages)->toHaveCount(1);
    if ($allowed) {
        expect($pages[0]->payload['web_bot_auth']['authority'])->toBe($host);
    } else {
        expect($pages[0]->payload)->not->toHaveKey('web_bot_auth');
    }
})->with([
    ['http://SITE.test:8080/base', 'site.test:8443', true],
    ['https://site.test', 'foreign.test', false],
    ['https://site.test', 'www.site.test', false],
    [null, 'site.test', false],
    ['', 'site.test', false],
    ['//site.test', 'site.test', false],
    ['ftp://site.test', 'site.test', false],
    ['http://localhost', 'localhost', false],
    ['https://LOCALHOST.:8443', 'localhost.', false],
]);

test('explicit signed host settings replace app.url even when invalid', function (string $setting, string $host, bool $allowed): void {
    $previous = $_ENV['BOTECT_SIGNED_HOSTS'] ?? null;
    try {
        $_ENV['BOTECT_SIGNED_HOSTS'] = $setting;
        $settings = require __DIR__.'/../../config/botect.php';
    } finally {
        if ($previous === null) {
            unset($_ENV['BOTECT_SIGNED_HOSTS']);
        } else {
            $_ENV['BOTECT_SIGNED_HOSTS'] = $previous;
        }
    }
    config(['app.url' => 'https://site.test', 'botect.web_bot_auth' => $settings['web_bot_auth']]);
    $request = Request::create("https://{$host}/signed");
    $request->headers->add([
        'Signature' => 'sig2=:YQ==:',
        'Signature-Agent' => '"https://you.com"',
        'Signature-Input' => 'sig2=("@authority" "signature-agent");tag="web-bot-auth"',
    ]);
    expect(WebBotAuthRequestFactory::capture($request) !== null)->toBe($allowed);
})->with([
    ['a.test, b.test', 'a.test', true],
    ['a.test, b.test', 'b.test', true],
    ['a.test, b.test', 'site.test', false],
    ['', 'site.test', false],
    ['(null)', 'site.test', false],
    ['true', 'site.test', false],
    ['site.test,', 'site.test', false],
    ['site.test,bad:443', 'site.test', false],
]);
