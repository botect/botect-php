<?php

declare(strict_types=1);
use Botect\ApiClient;
use Botect\Botect;
use Botect\Configuration;
use Botect\Contracts\Dispatcher;
use Botect\Contracts\FarmSignatureStore;
use Botect\Delivery;
use Botect\Exceptions\DeliveryException;
use Botect\Http\Response;
use Botect\Operation;
use Botect\Testing\ArrayVerdictCache;
use Botect\Testing\FakeDispatcher;
use Botect\Tests\FakeTransport;
use Botect\Verdict;

beforeEach(function (): void {
    $this->config = new Configuration('pk_test', 'sk_secret');
    $this->transport = new FakeTransport;
    $this->dispatcher = new FakeDispatcher;
    $this->cache = new ArrayVerdictCache;
    $this->sdk = new Botect($this->config, $this->dispatcher, $this->cache, $this->transport);
});

test('request APIs perform no HTTP and explicitly distinguish queued writes', function (): void {
    expect($this->sdk->verdict('sess_test')->action)->toBe('allow')
        ->and($this->sdk->loggedIn('sess_test'))->toBeTrue()
        ->and($this->transport->requests)->toBe([])
        ->and($this->dispatcher->deliveries)->toHaveCount(2);
    $this->dispatcher->accept = false;
    expect($this->sdk->loggedIn('sess_test'))->toBeFalse();
});

test('cached verdicts are scoped by request context and refreshed asynchronously', function (): void {
    $this->sdk->verdict('sess_test', ['path' => '/checkout']);
    $delivery = $this->dispatcher->deliveries[0];
    $this->transport->result = new Response(200, json_encode(['verdict' => 'definite', 'score' => 1, 'action' => 'block', 'detection_ids' => [12], 'reason' => 'Automation'], JSON_THROW_ON_ERROR));
    $this->sdk->deliver($delivery);
    expect($this->sdk->verdict('sess_test', ['path' => '/checkout'])->action)->toBe('block')
        ->and($this->sdk->verdict('sess_test', ['path' => '/profile'])->action)->toBe('allow')
        ->and($this->transport->requests)->toHaveCount(1)
        ->and($this->transport->requests[0]['url'])->toBe('https://api.botect.ai/v1/sessions/sess_test/verdict?path=%2Fcheckout');
});

test('verdict state separates cache keys and refresh payloads while preserving the legacy key', function (): void {
    foreach ([null, false, true] as $loggedIn) {
        $this->sdk->verdict('sess_state', ['path' => '/checkout'], $loggedIn);
    }
    [$legacy, $loggedOut, $loggedIn] = $this->dispatcher->deliveries;
    $legacyKey = hash('sha256', $this->config->namespace().'|sess_state|0|'.json_encode(['path' => '/checkout'], JSON_THROW_ON_ERROR));

    expect($legacy->payload['cache_key'])->toBe($legacyKey)
        ->and($legacy->payload)->not->toHaveKey('logged_in')
        ->and($loggedOut->payload['logged_in'])->toBeFalse()
        ->and($loggedIn->payload['logged_in'])->toBeTrue()
        ->and(array_unique(array_column([$legacy->payload, $loggedOut->payload, $loggedIn->payload], 'cache_key')))->toHaveCount(3)
        ->and([$legacy->id, $loggedOut->id, $loggedIn->id])->toHaveCount(3)
        ->and($legacy->id)->not->toBe($loggedOut->id)
        ->and($loggedOut->id)->not->toBe($loggedIn->id);
});

test('immediate verdict URLs include only an explicitly known login state', function (?bool $loggedIn, string $suffix): void {
    $this->transport->result = new Response(200, '{"verdict":"not_computed","score":0,"action":"allow","detection_ids":[],"reason":"Not computed"}');
    $this->sdk->lookupVerdict('sess_lookup', ['path' => '/checkout'], $loggedIn);

    expect($this->transport->requests[0]['url'])->toBe('https://api.botect.ai/v1/sessions/sess_lookup/verdict?path=%2Fcheckout'.$suffix);
})->with([
    'logged in' => [true, '&logged_in=1'],
    'logged out' => [false, '&logged_in=0'],
    'not said' => [null, ''],
]);

test('refresh delivery forwards only a boolean login state', function (mixed $loggedIn, string $suffix): void {
    $payload = ['context' => ['path' => '/checkout'], 'cache_key' => str_repeat('a', 64)];
    if ($loggedIn !== '__absent__') {
        $payload['logged_in'] = $loggedIn;
    }
    $delivery = Delivery::make(Operation::RefreshVerdict, 'sess_refresh', $payload);
    $this->transport->result = new Response(200, '{"verdict":"not_computed","score":0,"action":"allow","detection_ids":[],"reason":"Not computed"}');

    $this->sdk->deliver($delivery);

    expect($this->transport->requests[0]['url'])->toBe('https://api.botect.ai/v1/sessions/sess_refresh/verdict?path=%2Fcheckout'.$suffix);
})->with([
    'logged in' => [true, '&logged_in=1'],
    'logged out' => [false, '&logged_in=0'],
    'legacy delivery' => ['__absent__', ''],
    'invalid queued value' => [1, ''],
]);

test('a login invalidates cached verdicts and in-flight pre-login refreshes', function (): void {
    $this->sdk->verdict('sess_test');
    $old = $this->dispatcher->deliveries[0];
    $this->sdk->loggedIn('sess_test');
    $this->transport->result = new Response(200, json_encode(['verdict' => 'definite', 'score' => 1, 'action' => 'block', 'detection_ids' => [], 'reason' => 'Old evidence'], JSON_THROW_ON_ERROR));
    $this->sdk->deliver($old);
    expect($this->sdk->verdict('sess_test')->action)->toBe('allow');
});

test('unknown or unscored verdicts never stick in the cache', function (): void {
    $this->sdk->verdict('sess_test');
    $this->transport->result = new Response(200, json_encode((new Verdict)->toArray(), JSON_THROW_ON_ERROR));
    $this->sdk->deliver($this->dispatcher->deliveries[0]);
    expect($this->cache->get($this->dispatcher->deliveries[0]->payload['cache_key']))->toBeNull();
    $this->sdk->verdict('sess_test');
    expect($this->dispatcher->deliveries)->toHaveCount(2);
});

test('invalid tokens fail open without being sent or queued', function (string $token): void {
    expect($this->sdk->verdict($token)->action)->toBe('allow')
        ->and($this->sdk->loggedIn($token))->toBeFalse()
        ->and($this->dispatcher->deliveries)->toBe([]);
})->with(['', '../other', 'a?x=1', str_repeat('a', 129), "test\n"]);

test('logged-in request has no body or query and uses private authentication', function (): void {
    $this->transport->result = new Response(200, '{"logged_in":true,"asserted_at":"2026-09-08T00:00:00Z"}');
    (new ApiClient($this->config, $this->transport))->loggedIn('sess_test');
    expect($this->transport->requests[0])->toMatchArray(['method' => 'POST', 'url' => 'https://api.botect.ai/v1/sessions/sess_test/logged-in', 'body' => null])
        ->and($this->transport->requests[0]['headers']['Authorization'])->toBe('Bearer sk_secret')
        ->and($this->transport->requests[0]['headers'])->not->toHaveKey('Content-Type');
});

test('transport errors and malformed verdicts are safe retryable worker failures', function (string $body): void {
    $this->transport->result = new Response(200, $body);
    expect(fn () => (new ApiClient($this->config, $this->transport))->verdict('sess_test'))->toThrow(DeliveryException::class);
})->with(['<html>error</html>', 'null', '{}', '{"action":"block"}']);

test('classifies retryable HTTP failures without leaking response bodies', function (int $status, bool $retryable): void {
    $this->transport->result = new Response($status, 'sensitive diagnostic detail');
    try {
        (new ApiClient($this->config, $this->transport))->loggedIn('sess_test');
        test()->fail('Expected failure');
    } catch (DeliveryException $exception) {
        expect($exception->retryable)->toBe($retryable)->and($exception->getMessage())->not->toContain('sensitive');
    }
})->with([[401, false], [403, false], [404, true], [422, false], [429, true], [503, true], [302, false]]);

test('private API operations never run with only a site key', function (): void {
    $sdk = new Botect(new Configuration('pk_test'), $this->dispatcher, $this->cache, $this->transport);
    expect($sdk->verdict('sess_test')->action)->toBe('allow')->and($sdk->loggedIn('sess_test'))->toBeFalse()
        ->and($this->dispatcher->deliveries)->toBe([]);
});

test('legacy public ingest is never used to forward visitor events', function (): void {
    expect(fn () => (new ApiClient($this->config, $this->transport))->serverIngest(Operation::ForwardEvents, [], str_repeat('a', 64)))->toThrow(DeliveryException::class);
    expect($this->transport->requests)->toBe([]);
});

test('expired deliveries cannot make late login assertions', function (): void {
    $delivery = new Delivery(Operation::AssertLoggedIn, 'sess_test', [], str_repeat('a', 64), time() - 3601);
    expect(fn () => $this->sdk->deliver($delivery))->toThrow(DeliveryException::class);
    expect($this->transport->requests)->toBe([]);
});

test('cache and dispatcher outages cannot escape the verdict API', function (): void {
    $dispatcher = new class implements Dispatcher
    {
        public function dispatch(Delivery $delivery): bool
        {
            throw new RuntimeException('Queue unavailable');
        }
    };
    $sdk = new Botect($this->config, $dispatcher, $this->cache, $this->transport);
    expect($sdk->verdict('sess_test')->action)->toBe('allow')->and($sdk->loggedIn('sess_test'))->toBeFalse();
});

test('verified bot identity remains enforceable even without a numeric score', function (): void {
    $this->sdk->verdict('sess_verified');
    $this->transport->result = new Response(200, '{"verdict":"verified","score":0,"action":"block","detection_ids":[],"reason":"Customer rule blocks this verified crawler"}');
    $this->sdk->deliver($this->dispatcher->deliveries[0]);
    expect($this->sdk->verdict('sess_verified')->action)->toBe('block')
        ->and($this->sdk->verdict('sess_verified')->available())->toBeTrue();
});

test('422 diagnostics retain only field names without body messages or causes', function (): void {
    $this->transport->result = new Response(422, json_encode([
        'error' => 'Invalid payload', 'message' => 'secret top-level value', 'code' => 'INVALID_PAYLOAD',
        'details' => ['events.1.sent_at' => ['secret timestamp value'], 'events.0.payload.mouse_moves' => ['sess_private sk_secret alice@example.com']],
    ], JSON_THROW_ON_ERROR));
    $client = new ApiClient(new Configuration('pk_test', 'sk_secret', serverIngestEnabled: true), $this->transport);
    try {
        $client->serverIngest(Operation::ForwardEvents, [], str_repeat('a', 64));
        $this->fail('Expected 422');
    } catch (DeliveryException $exception) {
        expect($exception->status)->toBe(422)->and($exception->retryable)->toBeFalse()
            ->and($exception->validationFields)->toBe(['events.0.payload.mouse_moves', 'events.1.sent_at'])
            ->and($exception->getPrevious())->toBeNull()
            ->and(serialize($exception))->not->toContain('secret', 'sess_private', 'alice@example.com');
    }
});

test('malformed 422 diagnostics keep the original permanent HTTP failure', function (string $body): void {
    $this->transport->result = new Response(422, $body);
    try {
        (new ApiClient($this->config, $this->transport))->loggedIn('sess_test');
        $this->fail('Expected 422');
    } catch (DeliveryException $exception) {
        expect($exception->status)->toBe(422)->and($exception->retryable)->toBeFalse()
            ->and($exception->validationFields)->toBe([])->and($exception->getPrevious())->toBeNull()
            ->and($exception->getMessage())->toBe('Botect delivery returned HTTP 422.');
    }
})->with([
    '', '<html>secret</html>', '{', 'null', '[]', '{}', '{"details":null}', '{"details":"secret"}',
    '{"details":42}', '{"details":["secret"]}', '{"details":{}}',
    str_repeat('{"nested":', 40).'{}'.str_repeat('}', 40),
]);

test('non-422 responses never expose validation details', function (int $status, bool $retryable): void {
    $this->transport->result = new Response($status, '{"details":{"events.0.sent_at":["secret"]}}');
    try {
        (new ApiClient($this->config, $this->transport))->loggedIn('sess_test');
        $this->fail('Expected HTTP failure');
    } catch (DeliveryException $exception) {
        expect($exception->retryable)->toBe($retryable)->and($exception->validationFields)->toBe([])
            ->and($exception->getMessage())->toBe('Botect delivery returned HTTP '.$status.'.');
    }
})->with([[401, false], [404, true], [408, true], [425, true], [429, true], [503, true]]);

test('immediate lookup returns an inconclusive verdict without scheduling a refresh', function (): void {
    $data = ['verdict' => 'inconclusive', 'score' => 0, 'action' => 'allow', 'detection_ids' => [12], 'reason' => 'Scored without reaching a verdict'];
    $this->transport->result = new Response(200, json_encode($data, JSON_THROW_ON_ERROR));
    $verdict = $this->sdk->lookupVerdict('sess_test');

    expect($verdict->toArray())->toBe($data)->and($verdict->available())->toBeFalse()
        ->and($verdict->inconclusive())->toBeTrue()->and($this->transport->requests)->toHaveCount(1)
        ->and($this->dispatcher->deliveries)->toBe([]);
});

test('asynchronous refresh caches inconclusive evidence and cached reads do not refresh it', function (): void {
    $data = ['verdict' => 'inconclusive', 'score' => 0, 'action' => 'allow', 'detection_ids' => [12], 'reason' => 'Scored without reaching a verdict'];
    expect($this->sdk->verdict('sess_test')->inconclusive())->toBeFalse()->and($this->transport->requests)->toBe([]);
    $delivery = $this->dispatcher->deliveries[0];
    $this->transport->result = new Response(200, json_encode($data, JSON_THROW_ON_ERROR));
    $this->sdk->deliver($delivery);

    expect($this->cache->get($delivery->payload['cache_key'])->toArray())->toBe($data)
        ->and($this->sdk->verdict('sess_test')->toArray())->toBe($data)
        ->and($this->dispatcher->deliveries)->toHaveCount(1)->and($this->transport->requests)->toHaveCount(1);
});

test('farm-signature custom transports classify status before decoding and bound JSON types', function (int $status, string $body, bool $retryable): void {
    $this->transport->result = new Response($status, $body);
    try {
        (new ApiClient($this->config, $this->transport))->farmSignatureList();
        $this->fail('Expected refusal');
    } catch (DeliveryException $exception) {
        expect($exception->retryable)->toBe($retryable);
    }
})->with([[503, str_repeat('x', 1048577), true], [200, str_repeat('x', 1048577), false], [200, '[]', false], [200, '{"trusted_ranges":[[]]}', false]]);

test('v0.1.9 serialized deliveries retain operation payload identity and time with new consumers', function (Operation $operation, array $payload, string $response): void {
    $configuration = new Configuration('pk_test', 'sk_secret', serverIngestEnabled: true, farmSignaturesEnabled: true);
    $store = new class implements FarmSignatureStore
    {
        public function readCatalogue(string $id): ?array
        {
            throw new RuntimeException('Old deliveries must not load catalogues.');
        }

        public function writeCatalogue(string $id, array $catalogue): void
        {
            throw new RuntimeException('Old deliveries must not publish catalogues.');
        }

        public function read(): array
        {
            throw new RuntimeException('Old deliveries must not read new storage.');
        }

        public function update(Closure $change): mixed
        {
            throw new RuntimeException('Old deliveries must not mutate new storage.');
        }

        public function persistent(): bool
        {
            return true;
        }
    };
    $delivery = new Delivery($operation, 'sess_legacy', $payload, str_repeat('a', 64), time() - 10);
    $decoded = unserialize(serialize($delivery));
    $sdk = new Botect($configuration, $this->dispatcher, $this->cache, $this->transport, $store);
    $this->transport->result = new Response(200, $response);
    $sdk->deliver($decoded);
    expect($decoded->toArray())->toBe($delivery->toArray())->and($this->transport->requests)->toHaveCount(1);
    if (in_array($operation, [Operation::RecordPage, Operation::ForwardEvents], true)) {
        expect(json_decode($this->transport->requests[0]['body'], true))->toBe($payload)
            ->and($this->transport->requests[0]['headers']['Idempotency-Key'])->toBe($delivery->id);
    }
})->with([
    [Operation::AssertLoggedIn, [], '{"logged_in":true,"asserted_at":"2026-11-26T00:00:00Z"}'],
    [Operation::RefreshVerdict, ['context' => [], 'cache_key' => str_repeat('b', 64)], '{"verdict":"inconclusive","score":0,"action":"allow","detection_ids":[],"reason":"Legacy"}'],
    [Operation::RecordPage, ['schema_version' => 1, 'page_id' => str_repeat('c', 32), 'session_token' => 'sess_legacy', 'header_names' => ['host']], '{}'],
    [Operation::ForwardEvents, ['schema_version' => 1, 'events' => [['request_id' => 'event', 'sent_at' => '2026-11-25T00:00:00Z', 'relayed_at' => '2026-11-25T00:00:01.123456Z', 'type' => 'page', 'payload' => []]]], '{}'],
]);
