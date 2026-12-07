<?php

declare(strict_types=1);

use Botect\Botect;
use Botect\ClientIp;
use Botect\Configuration;
use Botect\Contracts\AddressListStore;
use Botect\Contracts\ChallengeRenderer;
use Botect\Contracts\Dispatcher;
use Botect\Contracts\FarmSignatureStore;
use Botect\Contracts\HttpTransport;
use Botect\Http\Response;
use Botect\Laravel\BotectServiceProvider;
use Botect\Laravel\Contracts\VerdictHandler;
use Botect\Laravel\Jobs\DeliverJob;
use Botect\Operation;
use Botect\Support\ChallengeTokens;
use Botect\Support\HeaderSignature;
use Botect\Testing\FakeDispatcher;
use Botect\Tests\FakeLogger;
use Botect\Verdict;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

require_once __DIR__.'/../AddressListFixtures.php';
require_once __DIR__.'/../ChallengeFixtures.php';

beforeEach(function () {
    config(['botect.enforcement.enabled' => true, 'botect.enforcement.address_lists.enabled' => true,
        'botect.enforcement.get_verdict' => false, 'botect.client_ip' => 'request']);
    $this->queue = new FakeDispatcher;
    $this->wire = new AddressListFixtureTransport;
    $this->logger = new FakeLogger;
    $this->app->instance(Dispatcher::class, $this->queue);
    $this->app->instance(HttpTransport::class, $this->wire);
    $this->app->instance(LoggerInterface::class, $this->logger);
    $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8']);
});

function addressWarm($test, string $tag = 'challenge_address'): Botect
{
    $test->wire->publish([[$tag, $tag === 'farm_range' ? '8.8.8.0/24' : '8.8.8.8', time() + 600]]);
    $sdk = app(Botect::class);
    expect($sdk->refreshAddressLists())->toBeTrue();

    return $sdk;
}

test('paid route denials precede verdicts and suppress scoring in either middleware order', function (array $middleware) {
    config(['botect.enforcement.get_verdict' => true, 'botect.tracking.enabled' => true, 'botect.server_ingest_enabled' => true,
        'botect.tracking.report_only' => ['paid/*']]);
    $sdk = addressWarm($this, 'block_address');
    $session = $sdk->sessionCookie($sdk->page());
    Route::post('/paid/work', fn () => throw new RuntimeException('Paid controller executed'))->middleware($middleware);
    $result = $this->withUnencryptedCookie('botect_server_session', $session)->post('/paid/work', [], ['X-Botect-Session' => 'sess_report']);
    $result->assertForbidden()->assertContent('Forbidden');
    expect($result->headers->getCookies())->toBe([])->and($this->queue->deliveries)->toBe([])
        ->and($this->wire->requests)->toHaveCount(2)->and($this->logger->records[0][2])
        ->toBe(['source' => 'address_list', 'network_prefix' => '8.8.8.0/24', 'reason' => 'block_address']);
})->with([[['botect.track', 'botect.enforce']], [['botect.enforce', 'botect.track']]]);

test('address-only challenge refuses non-renderable requests without a ticket', function (string $method, array $server, string $tag) {
    addressWarm($this, $tag);
    Route::any('/application', fn () => 'application')->middleware('botect.enforce');
    $response = $this->call($method, '/application', server: $server);
    $response->assertForbidden()->assertContent($method === 'HEAD' ? '' : 'Forbidden');
    expect($response->headers->getCookies())->toBe([])->and($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($this->logger->records[0][1])->toBe('challenge_refused')->and($this->queue->deliveries)->toBe([]);
})->with([['POST', [], 'farm_range'], ['HEAD', [], 'challenge_address'], ['GET', ['HTTP_ACCEPT' => 'application/json'], 'challenge_address'],
    ['GET', ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], 'challenge_address'], ['GET', ['HTTP_PURPOSE' => 'prefetch'], 'challenge_address'],
    ['GET', ['HTTP_SEC_PURPOSE' => 'prerender'], 'challenge_address'], ['GET', ['HTTP_SEC_FETCH_MODE' => 'cors'], 'challenge_address'], ['GET', ['HTTP_SEC_FETCH_DEST' => 'image'], 'challenge_address']]);

test('real web proof shares clearance between address and farm enforcement', function (bool $farmFirst) {
    config(['botect.server_ingest_enabled' => true, 'botect.enforcement.farm_signatures.enabled' => true, 'botect.enforcement.farm_signatures.action' => 'challenge']);
    $sdk = addressWarm($this);
    (new BotectServiceProvider($this->app))->boot($this->app->make(Router::class));
    Route::any('/protected', fn () => 'application')->middleware(['web', 'botect.enforce']);
    $headers = ['Accept' => 'text/html', 'User-Agent' => 'Browser'];
    $signature = HeaderSignature::hash(array_keys(Request::create('https://customer.test/protected', 'GET', server: ['HTTP_ACCEPT' => 'text/html', 'HTTP_USER_AGENT' => 'Browser'])->headers->all()));
    $farm = $this->app->make(FarmSignatureStore::class);
    sdkSeedEnforcement($farm, $sdk->configuration, sdkFarmSignatureListData(['signatures' => [$signature]]));
    if ($farmFirst) {
        $this->wire->publish([]);
        expect($sdk->refreshAddressLists())->toBeTrue();
    }
    $denial = $this->get('https://customer.test/protected', $headers)->assertForbidden();
    preg_match('/const c=(\{.*?\});/s', $denial->getContent(), $matches);
    $context = json_decode($matches[1], true, 8, JSON_THROW_ON_ERROR);
    $session = collect($denial->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === 'botect_server_session');
    $this->withUnencryptedCookie('botect_server_session', $session->getValue());
    $verified = $this->withCredentials()->postJson('https://customer.test/_botect/challenge', [
        'ticket' => $context['ticket'], 'answer' => hash('sha256', 'botect-js-v1:'.$context['nonce']),
    ], ['Origin' => 'https://customer.test', 'User-Agent' => 'Browser'])->assertNoContent();
    $pass = collect($verified->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === 'botect_challenge_pass');
    $this->withUnencryptedCookie('botect_challenge_pass', $pass->getValue());
    $events = array_values(array_filter($this->logger->records, fn ($row) => $row[1] === 'clearance_issued'));
    expect($events[0][2])->toBe(['source' => $farmFirst ? 'crowd' : 'address_list', 'network_prefix' => '8.8.8.0/24']);
    if ($farmFirst) {
        addressWarm($this);
        $this->post('https://customer.test/protected', [], $headers)->assertOk();
        addressWarm($this, 'block_address');
        $this->post('https://customer.test/protected', [], $headers)->assertForbidden();
    } else {
        $this->wire->publish([]);
        expect($sdk->refreshAddressLists())->toBeTrue();
        $this->get('https://customer.test/protected', $headers)->assertOk();
        config(['botect.enforcement.farm_signatures.action' => 'block']);
        $this->app->forgetInstance(Configuration::class);
        $this->app->forgetInstance(Botect::class);
        $this->get('https://customer.test/protected', $headers)->assertForbidden();
    }
})->with([true, false]);

test('softened hard blocks challenge and permit proof with ingest and farm disabled', function () {
    config(['botect.enforcement.address_lists.block_action' => 'challenge']);
    addressWarm($this, 'block_address');
    (new BotectServiceProvider($this->app))->boot($this->app->make(Router::class));
    Route::any('/protected', fn () => 'application')->middleware(['web', 'botect.enforce']);
    $headers = ['Accept' => 'text/html', 'User-Agent' => 'Browser'];
    $denial = $this->get('https://customer.test/protected', $headers)->assertForbidden();
    preg_match('/const c=(\{.*?\});/s', $denial->getContent(), $match);
    $context = json_decode($match[1], true, 8, JSON_THROW_ON_ERROR);
    $session = collect($denial->headers->getCookies())->first(fn ($c) => $c->getName() === 'botect_server_session');
    $this->withUnencryptedCookie('botect_server_session', $session->getValue());
    $verified = $this->withCredentials()->postJson('https://customer.test/_botect/challenge', [
        'ticket' => $context['ticket'], 'answer' => hash('sha256', 'botect-js-v1:'.$context['nonce']),
    ], ['Origin' => 'https://customer.test', 'User-Agent' => 'Browser'])->assertNoContent();
    $this->withUnencryptedCookie('botect_challenge_pass', $verified->headers->getCookies()[0]->getValue());
    $this->post('https://customer.test/protected', [], $headers)->assertOk();
    expect($this->queue->deliveries)->toBe([]);
});

test('master opt-out, authenticated and unknown login, and internal paths skip address checks', function (string $skip) {
    addressWarm($this, 'block_address');
    $path = '/protected';
    if ($skip === 'master') {
        config(['botect.enforcement.enabled' => false]);
    }
    if ($skip === 'unknown') {
        config(['botect.logged_in.resolver' => null]);
    }
    if ($skip === 'authenticated') {
        $this->actingAs(new User);
    }
    if ($skip === 'ingest') {
        $path = config('botect.ingest_path');
    }
    if ($skip === 'verifier') {
        $path = config('botect.enforcement.farm_signatures.path');
    }
    Route::get($path, fn () => 'application')->middleware('botect.enforce');
    $this->get($path)->assertOk();
})->with(['master', 'authenticated', 'unknown', 'ingest', 'verifier']);

test('throwing renderers and loggers and permissive verdict handlers cannot overturn address refusal', function () {
    addressWarm($this);
    $this->app->instance(ChallengeRenderer::class, new class implements ChallengeRenderer
    {
        public function render(array $context): string
        {
            throw new RuntimeException;
        }
    });
    $this->app->instance(VerdictHandler::class, new class implements VerdictHandler
    {
        public function handle(Request $request, Verdict $verdict): ?Symfony\Component\HttpFoundation\Response
        {
            return null;
        }
    });
    $this->app->instance(LoggerInterface::class, new class extends AbstractLogger
    {
        public function log($level, string|Stringable $message, array $context = []): void
        {
            throw new RuntimeException;
        }
    });
    Route::get('/protected', fn () => 'application')->middleware('botect.enforce');
    $this->get('/protected', ['Accept' => 'text/html'])->assertForbidden()->assertContent('Forbidden');
});

test('independent session enforcement runs after clearance or address-store damage', function (string $action, int $status, bool $damage) {
    config(['botect.enforcement.get_verdict' => true]);
    $sdk = addressWarm($this);
    $page = $sdk->page(loggedIn: false);
    $sdk->verdict($page->sessionToken, ['path' => '/protected'], false);
    $this->wire->intercept = fn () => new Response(200, json_encode(['verdict' => 'definite', 'score' => 1, 'action' => $action, 'detection_ids' => [], 'reason' => 'Server policy']));
    $sdk->deliver($this->queue->forOperation(Operation::RefreshVerdict)[0]);
    $this->withUnencryptedCookie('botect_server_session', $sdk->sessionCookie($page));
    if ($damage) {
        $store = $this->app->make(AddressListStore::class);
        $scope = $sdk->configuration->enforcementScope();
        $root = $store->read($scope)['active']['roots']['hosts'];
        $store->put($scope, $root['directory'], $root['digest'], 'damage');
    } else {
        $pass = (new ChallengeTokens($sdk->configuration))->clearance($page->sessionToken, new ClientIp('8.8.8.8', 'request'), 'Browser', 'https://customer.test');
        $this->withUnencryptedCookie('botect_challenge_pass', $pass);
    }
    Route::get('/protected', fn () => 'application')->middleware('botect.enforce');
    $this->get('https://customer.test/protected', ['User-Agent' => 'Browser'])->assertStatus($status);
    expect($this->logger->records)->toBe([]);
})->with([['block', 403, false], ['delay', 429, false], ['delay', 429, true]]);

test('maintenance command, dispatched job and retry use the worker address store', function () {
    $this->artisan('botect:refresh-address-lists')->assertSuccessful();
    $this->artisan('botect:refresh-address-lists', ['--dispatch' => true])->assertSuccessful();
    $job = unserialize(serialize(new DeliverJob($this->queue->forOperation(Operation::RefreshAddressLists)[0])));
    $this->wire->intercept = fn () => new Response(503, 'unavailable');
    $job->withFakeQueueInteractions();
    $job->handle($this->app->make(Botect::class));
    $job->assertReleased(30);
});

test('report-only session headers cannot supply the binding for a cleared POST', function () {
    config(['botect.enforcement.get_verdict' => true, 'botect.server_ingest_enabled' => true, 'botect.tracking.enabled' => true, 'botect.tracking.report_only' => ['paid']]);
    $sdk = addressWarm($this);
    $session = $sdk->page()->sessionToken;
    $pass = (new ChallengeTokens($sdk->configuration))->clearance($session, new ClientIp('8.8.8.8', 'request'), 'Browser', 'https://customer.test');
    $this->withUnencryptedCookie('botect_challenge_pass', $pass);
    Route::post('/paid', fn () => 'application')->middleware(['botect.track', 'botect.enforce']);
    $this->post('https://customer.test/paid', [], ['User-Agent' => 'Browser', 'X-Botect-Session' => $session])->assertForbidden();
    expect($this->queue->deliveries)->toBe([]);
});

test('cached routes are left to the router and legacy published enforcement config can omit address settings', function () {
    $provider = new BotectServiceProvider($this->app);
    $router = $this->app->make(Router::class);
    $this->app->instance('routes.cached', true);
    $provider->boot($router);
    $router->getRoutes()->refreshNameLookups();
    expect($router->getRoutes()->getByName('botect.challenge'))->toBeNull();
    $this->app->instance('routes.cached', false);
    $provider->boot($router);
    $router->getRoutes()->refreshNameLookups();
    expect($router->getRoutes()->getByName('botect.challenge'))->not->toBeNull();
    config(['botect.enforcement' => ['enabled' => true]]);
    $this->app->forgetInstance(Configuration::class);
    expect($this->app->make(Configuration::class)->addressListsEnabled)->toBeFalse();
    config(['botect.enforcement.address_lists.block_action' => 'deny']);
    expect(fn () => $provider->boot($router))->toThrow(InvalidArgumentException::class);
});

test('Laravel deferred address warmup runs through the provider termination dispatcher', function () {
    $this->app->forgetInstance(Dispatcher::class);
    config(['botect.delivery' => 'deferred']);
    $this->wire->publish([['block_address', '8.8.8.8', time() + 600]]);
    $sdk = $this->app->make(Botect::class);
    $ip = new ClientIp('8.8.8.8', 'resolver');
    expect($sdk->matchAddressList($ip, false)->action)->toBe('allow')->and($this->wire->requests)->toBe([]);
    $this->app->terminate();
    expect($sdk->matchAddressList($ip, false)->action)->toBe('block')->and($this->wire->requests)->toHaveCount(2);
});
