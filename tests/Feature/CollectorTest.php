<?php

declare(strict_types=1);

use Botect\Botect;
use Botect\Collector;
use Botect\Configuration;
use Botect\Contracts\HttpTransport;
use Botect\Http\Response;
use Botect\Tests\FakeTransport;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->freezeTime();
    $this->app->instance(HttpTransport::class, $this->http = new FakeTransport);
    $this->script = 'script.getAttribute("data-probe-endpoint");'
        .'JSON.stringify({session_token:s,ticket:v.ticket,probe:p()});';
    $this->cacheKey = 'botect:collector:at1:'.hash('sha256', config('botect.collector_url'));
    $this->http->result = new Response(200, $this->script);
    config(['botect.cache_store' => 'shared', 'cache.stores.shared' => ['driver' => 'array']]);
});

test('collector is a public stateless route and serves the configured store until the TTL expires', function () {
    $route = Route::getRoutes()->getByName('botect.collector');
    expect('/'.$route->uri())->toBe(Collector::ASSET)->and($route->gatherMiddleware())->toBe([]);
    config(['botect.collector_url' => 'https://cdn.example.org/collector.js']);
    $response = $this->withCookie('visitor', 'private')->get(Collector::ASSET);
    $response->assertOk()->assertContent($this->script)
        ->assertHeader('Content-Type', 'application/javascript; charset=utf-8')
        ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeaderMissing('Set-Cookie');
    expect($response->headers->hasCacheControlDirective('public'))->toBeTrue()
        ->and($response->getMaxAge())->toBe(3600)
        ->and($this->http->requests)->toBe([[
            'method' => 'GET', 'url' => 'https://cdn.example.org/collector.js',
            'headers' => ['Accept' => 'application/javascript'], 'body' => null,
        ]]);

    $this->http->result = new Response(200, $this->script.'// v2');
    app('cache')->store('array')->flush();
    $this->travel(3599)->seconds();
    $cached = $this->get(Collector::ASSET)->assertOk()->assertContent($this->script);
    expect($cached->getMaxAge())->toBe(1)->and($this->http->requests)->toHaveCount(1);
    $this->travel(1)->second();
    $this->get(Collector::ASSET)->assertOk()->assertContent($this->script.'// v2');
    expect($this->http->requests)->toHaveCount(2);
});

test('collector ignores the previous cache namespace and rejects incompatible cached and fetched scripts', function () {
    $cache = app('cache')->store('shared');
    $oldKey = 'botect:collector:'.hash('sha256', config('botect.collector_url'));
    $oldScript = 'script.getAttribute("data-probe-endpoint"); /* ticket */';
    $cache->forever($oldKey, ['body' => $this->script, 'fetched' => now()->timestamp]);
    $cache->forever($this->cacheKey, ['body' => $oldScript, 'fetched' => now()->timestamp]);
    $this->http->result = new Response(200, $oldScript);

    $this->get(Collector::ASSET)->assertStatus(503);
    expect($this->http->requests)->toHaveCount(1);
    $this->http->result = new Response(200, $this->script);
    $this->get(Collector::ASSET)->assertOk()->assertContent($this->script);
    expect($cache->get($this->cacheKey)['body'])->toBe($this->script);
});

test('refresh failures and lock contention preserve the last good copy', function () {
    config(['botect.collector_ttl' => 10]);
    $this->get(Collector::ASSET)->assertOk();
    $this->travel(7)->days();
    $lock = app('cache')->store('shared')->lock($this->cacheKey.':refresh', 15);
    expect($lock->get())->toBeTrue();
    $this->get(Collector::ASSET)->assertOk()->assertContent($this->script);
    expect($this->http->requests)->toHaveCount(1);
    $lock->release();

    foreach ([new RuntimeException('timeout'), new Response(502, $this->script), new Response(200, 'old script')] as $failure) {
        $this->http->result = $failure;
        $response = $this->get(Collector::ASSET)->assertOk()->assertContent($this->script)->assertHeaderMissing('Set-Cookie');
        expect($response->getMaxAge())->toBeLessThanOrEqual(10);
        $this->travel(1)->hour();
    }
    expect($this->http->requests)->toHaveCount(4);
    $this->http->result = new Response(200, $this->script.'// recovered');
    $this->get(Collector::ASSET)->assertOk()->assertContent($this->script.'// recovered');
});

test('collector rejects invalid upstream responses without caching errors', function (string $failure) {
    $this->http->result = match ($failure) {
        'timeout' => new RuntimeException('timeout'),
        'status' => new Response(302, $this->script),
        'html' => new Response(200, "\xEF\xBB\xBF  <html>{$this->script}</html>"),
        'oversized' => new Response(200, $this->script.str_repeat(' ', 262144)),
        'missing marker' => new Response(200, str_replace('data-probe-endpoint', '', $this->script)),
    };
    $response = $this->get(Collector::ASSET)->assertStatus(503)->assertContent('')->assertHeaderMissing('Set-Cookie');
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    $this->http->result = new Response(200, $this->script);
    $this->get(Collector::ASSET)->assertOk()->assertContent($this->script);
})->with(['timeout', 'status', 'html', 'oversized', 'missing marker']);

test('collector handles an unavailable store without throwing', function () {
    config(['botect.cache_store' => 'invalid']);
    $this->get(Collector::ASSET)->assertStatus(503);
});

test('collector template follows the local path and rejects unsafe or conflicting paths', function () {
    config(['botect.collector_path' => '/assets/signals.min.js']);
    expect(app(Botect::class)->collectorTemplate())->toContain('src="/assets/signals.min.js"')
        ->and(app(Configuration::class)->withTimeouts(100, 300)->collectorPath)->toBe('/assets/signals.min.js');
    foreach (['//evil.test/sdk.js', '/assets/../probe', '/_botect/probe', '/_botect/events', '/_botect/challenge'] as $path) {
        expect(fn () => new Configuration('pk_site', collectorPath: $path))->toThrow(InvalidArgumentException::class);
    }
});
