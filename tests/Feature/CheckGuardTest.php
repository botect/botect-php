<?php

declare(strict_types=1);

use Botect\Botect;
use Botect\Configuration;
use Botect\Contracts\HttpTransport;
use Botect\Http\Response;
use Botect\Laravel\BotectServiceProvider;
use Botect\Laravel\CheckFailureLogger;
use Botect\Laravel\CheckGuard;
use Botect\Laravel\Facades\Botect as Facade;
use Botect\Tests\FakeLogger;
use Botect\Tests\FakeTransport;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Psr\Log\LoggerInterface;

beforeEach(function () {
    $this->contract = json_decode(file_get_contents(__DIR__.'/../Fixtures/checks-contract.json'), true);
    $this->id = $this->contract['request']['request_id'];
    $this->app->instance(LoggerInterface::class, $this->logger = new FakeLogger);
    $this->app->instance(HttpTransport::class, $this->http = new FakeTransport);
    $this->withCredentials()->withServerVariables(['REMOTE_ADDR' => '8.8.8.8']);
    $this->path = '/_botect/check-bootstrap';
    Route::middleware('web')->get('/form', fn (CheckGuard $guard) => response($guard->collector('"><unsafe>')));
    Route::middleware('web')->post('/register', fn () => response()->json(Facade::check('signup', $this->id, email: 'visitor@example.org')));
});

test('the initial tag starts one signed session and refresh keeps it with a new ticket', function () {
    expect('/'.Route::getRoutes()->getByName('botect.check-bootstrap')->uri())->toBe($this->path);
    $page = $this->get('/form')->assertOk();
    $tag = $page->getContent();
    expect($tag)->toContain('data-probe-endpoint="/_botect/probe"', 'data-check-bootstrap="/_botect/check-bootstrap"',
        'src="/_botect/sdk.js?checks=1.9.0"', 'nonce="&quot;&gt;&lt;unsafe&gt;"')->not->toContain('cookie', 'sk_test_secret');
    preg_match('/data-bootstrap="([^"]+)"/', $tag, $matches);
    $first = json_decode(htmlspecialchars_decode($matches[1], ENT_QUOTES), true);
    $this->withUnencryptedCookie('botect_server_session', $page->getCookie('botect_server_session', false)->getValue());
    $refresh = $this->getJson($this->path, ['Sec-Fetch-Site' => 'same-origin'])->assertOk()->assertJsonCount(2);
    $cookie = $refresh->getCookie('botect_server_session');
    expect($refresh->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($refresh->json('session_token'))->toBe($first['session_token'])
        ->and($refresh->json('ticket'))->not->toBe($first['ticket'])
        ->and($cookie->isSecure())->toBeTrue()->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')->and($cookie->getPath())->toBe('/')
        ->and(app(Botect::class)->sessionToken($cookie->getValue()))->toBe($first['session_token']);
});

test('bootstrap allows legacy GETs without fetch metadata and rejects conflicting evidence', function () {
    $refresh = $this->getJson($this->path)->assertOk()->assertJsonCount(2)
        ->assertHeaderMissing('Access-Control-Allow-Origin')->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
    expect($refresh->headers->get('Cache-Control'))->toContain('private', 'no-store');
    foreach ([['Sec-Fetch-Site' => 'cross-site'], ['Origin' => 'https://other.test'], ['Sec-Fetch-Site' => 'same-site'],
        ['Origin' => 'http://localhost', 'Sec-Fetch-Site' => 'cross-site'],
        ['Origin' => 'null', 'Sec-Fetch-Site' => 'same-origin']] as $headers) {
        $response = $this->getJson($this->path, $headers)->assertForbidden();
        expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
    }
});

test('guard verifies local proof and forwards explicit nulls on failure regardless of admission settings', function () {
    config(['botect.check_timeout_ms' => 128, 'botect.protected_routes.action' => 'observe']);
    $fresh = $this->getJson($this->path, ['Origin' => 'http://localhost'])->assertOk();
    $this->withUnencryptedCookie('botect_server_session', $fresh->getCookie('botect_server_session', false)->getValue());
    $fields = ['botect_session' => $fresh->json('session_token'), 'botect_ticket' => $fresh->json('ticket'),
        'event' => 'order', 'request_id' => 'fake', 'email_verified' => true, 'ip' => '1.1.1.1'];
    $this->http->result = new Response(200, json_encode($this->contract['responses']['challenge']['body']));
    $this->post('/register', $fields)->assertJsonPath('decision', 'challenge')->assertJsonPath('action', 'allow');
    expect($this->http->timeoutCalls)->toBe([[128, 128]])
        ->and(json_decode($this->http->requests[0]['body'], true))->toBe([
            'request_id' => $this->id, 'event' => 'signup', 'session_token' => $fields['botect_session'],
            'ticket_id' => explode('.', $fields['botect_ticket'])[1], 'ip' => '8.8.8.8', 'email' => 'visitor@example.org',
        ]);
    $this->http->result = new Response(409, json_encode($this->contract['responses']['proof_required']['body']));
    foreach ([[], ['botect_ticket' => 'bad'] + $fields, ['botect_session' => 'other'] + $fields,
        ['botect_session' => []] + $fields, $fields] as $input) {
        if ($input === $fields) {
            $this->withServerVariables(['REMOTE_ADDR' => '1.1.1.1']);
        }
        $this->postJson('/register', $input)->assertJsonPath('action', 'challenge')->assertJsonPath('available', false);
        $sent = json_decode(end($this->http->requests)['body'], true);
        expect($sent)->toHaveKeys(['ticket_id', 'session_token'])->and($sent['ticket_id'])->toBeNull()->and($sent['session_token'])->toBeNull();
    }
    expect($this->logger->records)->toBe([]);
});

test('the default Laravel check transport avoids HTTP event listeners, global middleware and recording', function () {
    $this->app->forgetInstance(HttpTransport::class);
    Event::fake([RequestSending::class]);
    Http::preventStrayRequests();
    Http::globalRequestMiddleware(fn () => throw new RuntimeException('unexpected middleware'));
    $received = false;
    Http::fake(['*/checks' => function ($request) use (&$received) {
        $received = json_decode($request->body(), true)['email'] === 'visitor@example.org';

        return Http::response($this->contract['responses']['allow']['body']);
    }]);
    $result = app(Botect::class)->check('signup', $this->id, null, null, '8.8.8.8', 'visitor@example.org');
    expect($received)->toBeTrue()->and($result->available)->toBeTrue()->and($this->logger->records)->toBe([]);
    Event::assertNotDispatched(RequestSending::class);
    Http::assertNothingSent();
});

test('checks have independent configuration and isolated collector cache', function () {
    $legacy = 'data-probe-endpoint;{session_token:s,ticket:v.ticket,probe:p()}';
    $this->http->result = new Response(200, $legacy);
    $this->get('/_botect/sdk.js')->assertOk();
    $this->get('/_botect/sdk.js?checks=1.9.0')->assertStatus(503);
    $current = $legacy.';/*1.9.0 data-check-bootstrap prepareCheck check_snapshot check_form*/';
    $this->http->result = new Response(200, $current);
    $this->get('/_botect/sdk.js?checks=1.9.0')->assertOk()->assertContent($current);
    $this->get('/_botect/sdk.js')->assertContent($legacy);
    $config = (new Configuration('pk', checkTimeoutMs: 17, checkBootstrapPath: '/refresh'))->withTimeouts(100, 300);
    expect($config->checkTimeoutMs)->toBe(17)->and($config->checkBootstrapPath)->toBe('/refresh');
    foreach (['//evil', '/_botect/probe', '/_botect/challenge', '/_botect/events', '/_botect/sdk.js'] as $path) {
        expect(fn () => new Configuration('site', checkBootstrapPath: $path))->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => new Configuration('site', checkTimeoutMs: 0))->toThrow(InvalidArgumentException::class);
});

test('tracked form and bootstrap use one visitor and the refresh does not track another page', function () {
    config(['botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true]);
    $fake = Facade::fake();
    Route::middleware(['web', 'botect.track'])->get('/tracked', fn (CheckGuard $guard) => response('<head>'.$guard->collector().'</head>'));
    $page = $this->get('/tracked')->assertOk();
    $this->withUnencryptedCookie('botect_server_session', $page->getCookie('botect_server_session', false)->getValue());
    $refresh = $this->getJson($this->path, ['Sec-Fetch-Site' => 'same-origin'])->assertOk();
    expect($fake->deliveries)->toHaveCount(1)
        ->and(substr_count($page->getContent(), 'data-botect-sdk'))->toBe(1)
        ->and($page->getContent())->toContain($refresh->json('session_token'), '/_botect/events?page_token=')
        ->and($fake->deliveries[0]->payload['session_token'])->toBe($refresh->json('session_token'))
        ->and($refresh->headers->getCookies())->toHaveCount(1);
});

test('a pre-Checks config cache boots routes and resolves the SDK with shipped defaults', function () {
    $old = config('botect');
    unset($old['check_timeout_ms'], $old['check_bootstrap_path']);
    config(['botect' => $old]);
    $this->app->forgetInstance(Configuration::class);
    $router = new Router($this->app['events'], $this->app);
    (new BotectServiceProvider($this->app))->boot($router);
    $router->getRoutes()->refreshNameLookups();
    $config = app(Configuration::class);
    expect($config->checkTimeoutMs)->toBe(1500)->and($config->checkBootstrapPath)->toBe($this->path)
        ->and('/'.$router->getRoutes()->getByName('botect.check-bootstrap')->uri())->toBe($this->path)
        ->and(app(Botect::class)->collectorTemplate())->toContain('data-probe-endpoint="/_botect/probe"');
});

test('Checks inherit network options without HTTP recording, debug or middleware', function (bool $lazy) {
    $this->app->forgetInstance(HttpTransport::class);
    Http::preventStrayRequests();
    $options = ['proxy' => 'http://proxy.test:8080', 'verify' => '/etc/custom-ca.pem', 'timeout' => 30,
        'debug' => true, 'allow_redirects' => true, 'headers' => ['X-Route' => 'test']];
    Http::globalOptions($lazy ? fn () => $options : $options);
    Http::globalRequestMiddleware(fn () => throw new RuntimeException('unexpected middleware'));
    $seen = [];
    Http::fake(function ($request, $options) use (&$seen) {
        $seen[] = [$options['proxy'], $options['verify'], $options['timeout'], $options['allow_redirects'],
            $options['debug'] ?? false, $request->hasHeader('X-Route', 'test'), $request->hasHeader('User-Agent', 'botect-sdk-php/0.1')];

        return Http::response(str_ends_with($request->url(), '/outcome')
            ? $this->contract['outcome']['response'] : $this->contract['responses']['allow']['body']);
    });
    $sdk = app(Botect::class);
    expect($sdk->check('signup', $this->id, null, null, '8.8.8.8')->available)->toBeTrue()
        ->and($sdk->reportCheckOutcome($this->id, 'succeeded'))->toBe($this->contract['outcome']['response'])
        ->and($seen)->toBe(array_fill(0, 2, [$options['proxy'], $options['verify'], 1.5, false, false, true, true]));
    Http::assertNothingSent();
})->with([true, false]);

test('a failed check warns once per event and code, without visitor details', function () {
    $this->http->result = new RuntimeException('timed out for visitor@example.org');
    foreach (range(1, 3) as $ignored) {
        $this->post('/register')->assertJsonPath('available', false)->assertJsonPath('action', 'allow');
    }
    app(Botect::class)->check('login', $this->id, null, null, '8.8.8.8', 'visitor@example.org');
    expect(array_column($this->logger->records, 0))->toBe(['warning', 'warning'])
        ->and(array_column(array_column($this->logger->records, 2), 'event'))->toBe(['signup', 'login'])
        ->and($this->logger->records[0][2])->toMatchArray(['code' => 'CHECK_UNAVAILABLE', 'timeout_ms' => 1500])
        ->and(array_keys($this->logger->records[0][2]))->toBe(['event', 'code', 'duration_ms', 'timeout_ms'])
        ->and(json_encode($this->logger->records))->not->toContain('visitor', '8.8.8.8', $this->id);
    $this->travel(301)->seconds();
    $this->post('/register');
    expect($this->logger->records)->toHaveCount(3);
});

test('answers from Botect are not reported as failures', function () {
    foreach ($this->contract['responses'] as $example) {
        if (! in_array($example['body']['code'], ['CHECK_COMPLETED', 'CHECK_BYPASSED', 'CHECKS_DISABLED', 'PROOF_REQUIRED'], true)) {
            continue;
        }
        $this->http->result = new Response($example['status'], json_encode($example['body']));
        $this->post('/register')->assertJsonPath('code', $example['body']['code']);
    }
    expect($this->logger->records)->toBe([]);
});

test('a failure before the request warns once and never logs caller text', function () {
    $this->withServerVariables(['REMOTE_ADDR' => 'invalid'])->post('/register')->assertJsonPath('code', 'INVALID_CLIENT_IP');
    app(Botect::class)->check('visitor@example.org', $this->id, null, null, '8.8.8.8');
    expect($this->http->requests)->toBe([])
        ->and(array_map(fn ($record) => [$record[2]['event'], $record[2]['code']], $this->logger->records))
        ->toBe([['signup', 'INVALID_CLIENT_IP'], ['unknown', 'UNKNOWN_CHECK_EVENT']]);
});

test('a broken cache still warns and a broken logger never changes the answer', function () {
    $broken = Mockery::mock(Repository::class);
    $broken->shouldReceive('add')->andThrow(new RuntimeException('cache down'));
    $this->app->bind(CheckFailureLogger::class, fn ($app) => new CheckFailureLogger($app->make(LoggerInterface::class), $app->make(Configuration::class), $broken));
    $this->http->result = new RuntimeException('down');
    $check = fn () => app(Botect::class)->check('signup', $this->id, null, null, '8.8.8.8');
    $check();
    $check();
    expect($this->logger->records)->toHaveCount(2);
    $this->app->bind(LoggerInterface::class, fn () => throw new RuntimeException('no logger'));
    expect($check()->action)->toBe('allow');
});

test('a broken logger does not stop the form or the guard', function () {
    config(['botect.client_ip' => 'request', 'botect.delivery' => 'deferred']);
    $this->app->bind(LoggerInterface::class, fn () => throw new RuntimeException('no logger'));
    $this->get('/form')->assertOk()->assertSee('data-check-bootstrap', false);
    $this->withServerVariables(['REMOTE_ADDR' => 'invalid'])->post('/register')->assertOk()
        ->assertJsonPath('code', 'INVALID_CLIENT_IP')->assertJsonPath('action', 'allow');
});

test('a cache that cannot save still lets the warning through', function () {
    config(['cache.stores.none' => ['driver' => 'null'], 'botect.cache_store' => 'none']);
    $this->http->result = new RuntimeException('down');
    app(Botect::class)->check('signup', $this->id, null, null, '8.8.8.8');
    expect($this->logger->records)->toHaveCount(1);
});
