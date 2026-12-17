<?php

declare(strict_types=1);

use Botect\Botect;
use Botect\ClientIp;
use Botect\Configuration;
use Botect\Contracts\HttpTransport;
use Botect\Http\Response;
use Botect\Laravel\AdmissionGuard;
use Botect\Laravel\Contracts\ClientIpResolver;
use Botect\Tests\FakeLogger;
use Botect\Tests\FakeTransport;
use Illuminate\Support\Facades\Route;
use Psr\Log\LoggerInterface;

beforeEach(function () {
    $this->app->instance(HttpTransport::class, $this->http = new FakeTransport);
    $this->app->instance(LoggerInterface::class, $this->logger = new FakeLogger);
    $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->withCredentials();
    Route::middleware('web')->get('/bootstrap', fn (AdmissionGuard $guard) => $guard->bootstrap());
    Route::middleware('web')->post('/paid', fn (AdmissionGuard $guard) => response()->json($guard->check('lyrics')));
    $this->probe = [
        'collector_version' => '1.8.0', 'js_passed' => true, 'webdriver' => false, 'headless_ua' => false,
        'headless' => false, 'zero_viewport' => false, 'missing_plugins' => false, 'navigator_anomaly' => false, 'languages' => ['en'],
    ];
    $this->bootstrap = function () {
        $response = $this->getJson('/bootstrap?session_token=browser')->assertOk();
        $this->withUnencryptedCookie('botect_server_session', $response->getCookie('botect_server_session', false)->getValue());

        return $response->json();
    };
});

test('bootstrap ignores input, sets a secure cookie, and reuses only a verified session', function () {
    $first = ($this->bootstrap)();
    $response = $this->getJson('/bootstrap')->assertOk()->assertJsonCount(2);
    $cookie = $response->getCookie('botect_server_session');
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($cookie->isSecure())->toBeTrue()->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')->and($cookie->getPath())->toBe('/')
        ->and(app(Botect::class)->sessionToken($cookie->getValue()))->toBe($first['session_token'])
        ->and($first['session_token'])->not->toBe('browser')
        ->and($response->json('session_token'))->toBe($first['session_token'])
        ->and($response->json('ticket'))->not->toBe($first['ticket']);
    $this->withUnencryptedCookie('botect_server_session', 'bad-signature');
    expect(($this->bootstrap)()['session_token'])->not->toBe($first['session_token']);
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->getJson('/bootstrap')->assertStatus(503);
    expect($this->http->requests)->toBe([]);
});

test('probe outside web accepts an encrypted cookie and forwards only verified facts', function () {
    $data = ($this->bootstrap)();
    $this->http->result = new Response(200, '{"accepted":true}');
    $response = $this->postJson('/_botect/probe', $data + ['probe' => $this->probe, 'ip' => '1.1.1.1']);
    $response->assertOk()->assertExactJson(['accepted' => true]);
    [, $id, $iat] = explode('.', $data['ticket']);
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->http->requests)->toHaveCount(1);
    $sent = $this->http->requests[0];
    expect($sent['url'])->toBe('https://api.botect.ai/v1/sessions/'.$data['session_token'].'/verified-probe')
        ->and($sent['method'])->toBe('POST')->and($sent['headers']['Authorization'])->toBe('Bearer sk_test_secret')
        ->and(json_decode($sent['body'], true))->toBe(['ticket_id' => $id, 'expires_at' => (int) $iat + 60, 'ip' => '8.8.8.8', 'probe' => $this->probe]);
});

test('legacy header and probe field cannot supply a valid ticket', function () {
    $data = ($this->bootstrap)();
    $this->postJson('/paid', [], [
        'X-Botect-Session' => $data['session_token'],
        'X-Botect-Proof' => $data['ticket'],
    ])->assertJsonPath('admission.decision', 'retry')->assertJsonPath('admission.reason', 'ticket_missing');
    $this->postJson('/_botect/probe', [
        'session_token' => $data['session_token'], 'proof' => $data['ticket'], 'probe' => $this->probe,
    ])->assertUnprocessable();
    expect($this->http->requests)->toBe([]);
});

test('probe requires a positive synchronous acknowledgement', function ($status, $body) {
    $this->http->result = $status ? new Response($status, $body) : new RuntimeException;
    $response = $this->postJson('/_botect/probe', ($this->bootstrap)() + ['probe' => $this->probe]);
    $response->assertExactJson(['accepted' => false]);
    expect($response->status())->not->toBe(200)->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->http->requests)->toHaveCount(1);
})->with([[202, '{"accepted":true}'], [200, '{"accepted":1}'], [200, '{'], [409, '{"accepted":false}'], [0, '']]);

test('probe and admission recheck current cookie and trusted IP, rejecting malformed input locally', function () {
    $data = ($this->bootstrap)();
    $body = $data + ['probe' => $this->probe];
    $headers = ['X-Botect-Session' => $data['session_token'], 'X-Botect-Ticket' => $data['ticket']];
    $this->postJson('/_botect/probe', $body, ['Origin' => 'https://other.example'])->assertForbidden();
    foreach ([['js_passed' => 1], ['languages' => [1]], ['collector_version' => 'bad'], ['ticket' => 'leak']] as $bad) {
        $this->postJson('/_botect/probe', $data + ['probe' => $bad + $this->probe])->assertUnprocessable();
    }
    $this->postJson('/_botect/probe', ['ticket' => $data['ticket'].' '] + $body)->assertStatus(409);
    $this->postJson('/_botect/probe', ['session_token' => 'other'] + $body)->assertStatus(409);
    foreach (['1.1.1.1', '127.0.0.1', '8.8.8.8'] as $ip) {
        $this->withServerVariables(['REMOTE_ADDR' => $ip]);
        if ($ip === '8.8.8.8') {
            $this->withUnencryptedCookie('botect_server_session', 'tampered');
        }
        $this->postJson('/_botect/probe', $body)->assertStatus(409);
        $this->postJson('/paid', [], $headers)->assertJsonPath('admission.decision', 'retry');
    }
    expect($this->http->requests)->toBe([]);
});

test('guard observes and records then enforces server decisions and ignores browser assertions', function () {
    config(['botect.admission_timeout_ms' => 275]);
    $data = ($this->bootstrap)();
    $headers = ['X-Botect-Session' => $data['session_token'], 'X-Botect-Ticket' => $data['ticket']];
    $this->http->result = new Response(200, '{"decision":"deny","reason":"headless_ua"}');
    $this->postJson('/paid', ['route' => 'free', 'logged_in' => true, 'request_id' => 'fake'], $headers)
        ->assertJsonPath('allowed', true)->assertJsonPath('admission.decision', 'deny');
    $sent = json_decode($this->http->requests[0]['body'], true);
    expect($sent['logged_in'])->toBeFalse()->and($sent['route'])->toBe('lyrics')->and($sent['request_id'])->not->toBe('fake')
        ->and($this->http->timeoutCalls)->toBe([[200, 275]])
        ->and($this->logger->records[0][2]['decision'])->toBe('deny');
    config(['botect.protected_routes.action' => 'enforce']);
    $this->postJson('/paid', [], $headers)->assertJsonPath('allowed', false);
    $this->http->result = new Response(200, '{"decision":"admit","reason":"verified"}');
    $this->postJson('/paid', [], $headers)->assertJsonPath('allowed', true);
});

test('only enforced outage allows spend the shared hourly cap', function () {
    config(['botect.protected_routes.hourly_allow_cap' => 1, 'botect.cache_store' => 'shared',
        'cache.stores.shared' => ['driver' => 'array']]);
    $data = ($this->bootstrap)();
    $headers = ['X-Botect-Session' => $data['session_token'], 'X-Botect-Ticket' => $data['ticket']];
    $this->http->result = new Response(503);
    $this->postJson('/paid', [], $headers)->assertJsonPath('allowed', true);
    config(['botect.protected_routes.action' => 'enforce']);
    $this->postJson('/paid')->assertJsonPath('allowed', false)->assertJsonPath('admission.decision', 'retry');
    $this->http->result = new Response(200, '{"decision":"retry","reason":"ticket_missing","retry_after_ms":250}');
    $this->postJson('/paid', [], $headers)->assertJsonPath('allowed', false);
    $this->http->result = new Response(503);
    $this->postJson('/paid', [], $headers)->assertJsonPath('allowed', true)->assertJsonPath('admission.decision', 'unavailable');
    $this->app->forgetInstance(Botect::class);
    $this->postJson('/paid', [], $headers)->assertJsonPath('allowed', false);
    expect(array_column(array_column($this->logger->records, 2), 'unavailable_allow'))->toBe([false, false, false, true, false]);
    $key = 'botect:unavailable:'.app(Configuration::class)->namespace().':'.intdiv(now()->getTimestamp(), 3600);
    expect(app('cache')->store('shared')->get($key))->toBe(1);
    app('cache')->store('shared')->put($key, '1', 3600);
    config(['botect.protected_routes.hourly_allow_cap' => 2]);
    $this->postJson('/paid', [], $headers)->assertJsonPath('allowed', true);
    $this->postJson('/paid', [], $headers)->assertJsonPath('allowed', false);
    $this->travel(1)->hour();
    config(['botect.protected_routes.on_unavailable' => 'deny']);
    $this->postJson('/paid', [], $headers)->assertJsonPath('allowed', false);
    config(['botect.protected_routes.on_unavailable' => 'allow']);
    $this->postJson('/paid', [], $headers)->assertJsonPath('allowed', true);
    config(['botect.cache_store' => 'missing']);
    $this->postJson('/paid', [], $headers)->assertJsonPath('allowed', false);
});

test('first-party template is inert and uses the configured local probe while ordinary tags stay unchanged', function () {
    config(['botect.probe_path' => '/local/probe']);
    $sdk = app(Botect::class);
    expect($sdk->collectorTemplate())->toStartWith('<template')->toContain('src="/_botect/sdk.js"', 'data-probe-endpoint="/local/probe"', 'data-site-key="pk_test"')
        ->not->toContain('data-bootstrap')
        ->and($sdk->collector())->not->toContain('data-probe-endpoint');
    expect(fn () => new Configuration('pk_site', probePath: '//other'))->toThrow(InvalidArgumentException::class);
    expect(fn () => new Configuration('pk_site', probePath: '/_botect/events'))->toThrow(InvalidArgumentException::class);
});

test('Laravel admit requires both live headers even with valid caller overrides', function () {
    $data = ($this->bootstrap)();
    Route::middleware('web')->post('/direct', function () use ($data) {
        $result = \Botect\Laravel\Facades\Botect::admit($data['session_token'], 'lyrics', [
            'ticket' => $data['ticket'], 'client_ip' => new ClientIp('8.8.8.8', 'request'),
            'cookie' => request()->cookie('botect_server_session'), 'logged_in' => true,
        ]);

        return response()->json($result);
    });
    $this->postJson('/direct', [], ['X-Botect-Session' => $data['session_token']])->assertJsonPath('decision', 'retry');
    $this->postJson('/direct', [], ['X-Botect-Ticket' => $data['ticket']])->assertJsonPath('decision', 'retry');
    expect($this->http->requests)->toBe([]);
    $this->http->result = new Response(200, '{"decision":"admit","reason":"verified"}');
    $this->postJson('/direct', [], ['X-Botect-Session' => $data['session_token'], 'X-Botect-Ticket' => $data['ticket']])->assertJsonPath('decision', 'admit');
    expect(json_decode($this->http->requests[0]['body'], true)['logged_in'])->toBeFalse();
});

test('a resolver marking the same IP inferred invalidates all three steps', function () {
    $data = ($this->bootstrap)();
    $this->mock(ClientIpResolver::class)->shouldReceive('resolve')->andReturn(new ClientIp('8.8.8.8', 'header', true));
    $this->getJson('/bootstrap')->assertStatus(503);
    $this->postJson('/_botect/probe', $data + ['probe' => $this->probe])->assertStatus(409);
    $this->postJson('/paid', [], ['X-Botect-Session' => $data['session_token'], 'X-Botect-Ticket' => $data['ticket']])
        ->assertJsonPath('admission.decision', 'retry');
    expect($this->http->requests)->toBe([]);
});
