<?php

declare(strict_types=1);

use Botect\Actions\RefreshAddressListsAction;
use Botect\ApiClient;
use Botect\Botect;
use Botect\ClientIp;
use Botect\Configuration;
use Botect\Contracts\HttpTransport;
use Botect\Contracts\ResponseLimitAwareTransport;
use Botect\Contracts\TimeoutAwareTransport;
use Botect\Delivery;
use Botect\Delivery\DeferredDispatcher;
use Botect\Http\Response;
use Botect\Operation;
use Botect\Storage\MemoryAddressListStore;
use Botect\Testing\FakeDispatcher;

require_once __DIR__.'/../AddressListFixtures.php';

beforeEach(function () {
    $this->cfg = new Configuration('site', 'secret', addressListsEnabled: true);
    $this->wire = new AddressListFixtureTransport([['block_address', '8.8.8.8', time() + 500]]);
    $this->store = new MemoryAddressListStore;
    $this->sdk = Botect::create($this->cfg, transport: $this->wire, addressListStore: $this->store);
    $this->ip = new ClientIp('8.8.8.8', 'request');
    $this->action = new RefreshAddressListsAction($this->cfg, $this->store);
    $this->client = new ApiClient($this->cfg, $this->wire);
    $this->queue = new FakeDispatcher;
});

test('refresh authenticates, publishes and revalidates only the verified complete version', function () {
    expect($this->sdk->refreshAddressLists())->toBeTrue()->and($this->sdk->matchAddressList($this->ip, false)->action)->toBe('block')
        ->and($this->sdk->refreshAddressLists())->toBeTrue()->and($this->wire->requests)->toHaveCount(3);
    [$method,$url,$headers,$body] = $this->wire->requests[0];
    expect([$method, $url, $headers['Authorization'], $body])->toBe(['GET', 'https://api.botect.ai/v1/address-lists', 'Bearer secret', null])
        ->and($this->wire->requests[2][1])->toEndWith('?known_version='.$this->wire->manifest['version']);
});

test('permanent failures invalidate and transient failures preserve the original expiry', function (int $status, bool $preserve) {
    expect($this->sdk->refreshAddressLists())->toBeTrue();
    $scope = $this->cfg->enforcementScope();
    $original = $this->store->read($scope)['active'];
    $this->wire->intercept = fn () => new Response($status, 'malformed error body');
    expect($this->sdk->refreshAddressLists())->toBeFalse()
        ->and($this->store->read($scope)['active'] ?? null)->toBe($preserve ? $original : null)
        ->and($this->store->read($scope)['backoff'])->toBeGreaterThanOrEqual(time() + 29);
})->with([[401, false], [402, false], [403, false], [404, false], [422, false], [408, true], [425, true], [429, true], [503, true]]);

test('invalid manifest and page bodies cannot be published', function (string $fault) {
    $this->wire->intercept = static function ($url, $data) use ($fault) {
        if (! isset($data['records'])) {
            if ($fault === 'schema') {
                $data['schema_version'] = 2;
            }
            if ($fault === 'expired') {
                $data['generated_at'] -= 1801;
                $data['refresh_after'] -= 1801;
                $data['expires_at'] -= 1801;
            }
            if ($fault === 'unchanged') {
                $data['status'] = 'unchanged';
            }
        } else {
            if ($fault === 'page') {
                $data['page']++;
            }
            if ($fault === 'version') {
                $data['version'] = str_repeat('0', 64);
            }
            if ($fault === 'count') {
                $data['records'] = [];
            }
            if ($fault === 'hash') {
                $data['records'][0][2]++;
            }
            if ($fault === 'object') {
                $data['records'][0] = (object) $data['records'][0];
            }
            if ($fault === 'size') {
                return new Response(200, str_repeat(' ', 1048577));
            }
        }

        return new Response(200, json_encode($data, JSON_THROW_ON_ERROR));
    };
    expect($this->sdk->refreshAddressLists())->toBeFalse()->and($this->sdk->matchAddressList($this->ip, false)->action)->toBe('allow');
})->with(['schema', 'expired', 'unchanged', 'page', 'version', 'count', 'hash', 'object', 'size']);

test('a repeated missing page discards staging rereads the manifest and backs off', function () {
    $this->wire->intercept = fn ($url, $data) => isset($data['records']) ? new Response(410, 'gone') : null;
    expect($this->sdk->refreshAddressLists())->toBeFalse()->and($this->wire->requests)->toHaveCount(4)
        ->and($this->store->read($this->cfg->enforcementScope())['backoff'])->toBeGreaterThanOrEqual(time() + 29);
});

test('disabled mid-download immediately removes prior evidence', function () {
    expect($this->sdk->refreshAddressLists())->toBeTrue();
    $this->wire->publish([['challenge_address', '8.8.8.8', time() + 60]]);
    $disabled = (new AddressListFixtureTransport)->manifest;
    $disabled['version'] = null;
    $disabled['status'] = 'disabled';
    $disabled['expires_at'] = $disabled['generated_at'];
    $this->wire->intercept = fn ($url, $data) => isset($data['records']) ? new Response(200, json_encode($disabled)) : null;
    expect($this->sdk->refreshAddressLists())->toBeFalse()->and($this->sdk->matchAddressList($this->ip, false)->action)->toBe('allow')
        ->and($this->store->read($this->cfg->enforcementScope())['refresh'])->toBe($disabled['refresh_after']);
});

test('non-retimable transport checkpoints after one call and rejects obsolete deliveries', function () {
    $wire = new class($this->wire) implements HttpTransport
    {
        public function __construct(private AddressListFixtureTransport $wire) {}

        public function send(string $method, string $url, array $headers, ?string $body): Response
        {
            return $this->wire->send($method, $url, $headers, $body);
        }
    };
    $client = new ApiClient($this->cfg, $wire);
    expect($this->action->dispatch($this->queue))->toBeTrue()->and($this->action->dispatch($this->queue))->toBeFalse();
    $first = $this->queue->deliveries[0];
    expect($this->action->execute($first, $client))->toBeNull()->and($this->wire->requests)->toHaveCount(1);
    expect($this->action->dispatch($this->queue))->toBeTrue()->and($this->action->execute($first, $client))->toBeFalse()
        ->and($this->action->execute($this->queue->deliveries[1], $client))->toBeTrue()->and($this->wire->requests)->toHaveCount(2);
});

test('deferred refresh checkpoints a slow page using only the remaining drain allowance', function () {
    $this->wire->intercept = static function ($url, $data) {
        if (isset($data['records'])) {
            usleep(160000);
        }

        return null;
    };
    $deferred = new DeferredDispatcher(fn () => usleep(140000), budgetMs: 370, sendAddressRefresh: fn ($d, $deadline) => $this->action->execute($d, $this->client, $deadline));
    $deferred->dispatch(Delivery::make(Operation::AssertLoggedIn, 'sess_test'));
    $this->action->dispatch($deferred);
    expect($deferred->drain()->sent)->toBe(2)->and($this->wire->requests)->toHaveCount(2)
        ->and($this->wire->timeouts[0][1])->toBeLessThanOrEqual(132)
        ->and($this->store->read($this->cfg->enforcementScope())['stage']['phase'])->toBe('compile')
        ->and($deferred->drain()->sent)->toBe(0)->and($this->sdk->refreshAddressLists())->toBeTrue()->and($this->wire->requests)->toHaveCount(2);
});

test('a fast multi-page list completes inside one queue invocation', function () {
    $records = [];
    for ($i = 0; $i < 8200; $i++) {
        $records[] = ['block_address', long2ip(0x08000000 + $i), time() + 1800];
    }
    usort($records, fn ($a, $b) => strcmp($a[1], $b[1]));
    $this->wire->publish($records);
    $this->action->dispatch($this->queue);
    expect($this->action->execute($this->queue->deliveries[0], $this->client))->toBeTrue()->and($this->wire->requests)->toHaveCount(3);
});

test('unchanged revalidation detects an evicted node and downloads a full repair', function () {
    expect($this->sdk->refreshAddressLists())->toBeTrue();
    $scope = $this->cfg->enforcementScope();
    $root = $this->store->read($scope)['active']['roots']['hosts'];
    $this->store->prune($scope, $root['directory']);
    expect($this->sdk->refreshAddressLists())->toBeTrue()
        ->and($this->wire->requests[2][1])->toContain('?known_version=')
        ->and($this->wire->requests[3][1])->toEndWith('/address-lists')
        ->and($this->wire->requests)->toHaveCount(5)
        ->and($this->sdk->matchAddressList($this->ip, false)->action)->toBe('block');
});

test('expired local evidence allows and repeated matching cannot extend its lifetime', function () {
    expect($this->sdk->refreshAddressLists())->toBeTrue();
    $scope = $this->cfg->enforcementScope();
    $expired = time() - 1;
    $this->store->update($scope, static function (array &$state) use ($expired) {
        $state['active']['manifest']['expires_at'] = $expired;
    });
    expect($this->sdk->matchAddressList($this->ip, false)->action)->toBe('allow')
        ->and($this->sdk->matchAddressList($this->ip, false)->action)->toBe('allow')
        ->and($this->store->read($scope)['active']['manifest']['expires_at'])->toBe($expired)
        ->and($this->wire->requests)->toHaveCount(2);
});

test('list requests propagate the one MiB cap and remaining time allowance together', function () {
    $transport = new class implements ResponseLimitAwareTransport, TimeoutAwareTransport
    {
        public array $limits = [];

        public function withTimeouts(int $connectTimeoutMs, int $timeoutMs): static
        {
            $this->limits[] = [$connectTimeoutMs, $timeoutMs];

            return $this;
        }

        public function withResponseLimit(int $bytes): static
        {
            $this->limits[] = $bytes;

            return $this;
        }

        public function send(string $method, string $url, array $headers, ?string $body): Response
        {
            return new Response(200, '{}');
        }
    };
    $client = new ApiClient($this->cfg, $transport);
    $client->addressListRead(null, null, 20, 42);
    $client->addressListRead(str_repeat('0', 64), 0, 8, 11);
    expect($transport->limits)->toBe([[20, 42], 1048576, [8, 11], 1048576]);
});

test('an exhausted drain releases only its reserved refresh and preserves staging', function (int $budget) {
    $scope = $this->cfg->enforcementScope();
    $stage = ['directory' => str_repeat('a', 32), 'phase' => 'manifest'];
    $this->store->update($scope, function (array &$state) use ($stage) {
        $state['stage'] = $stage;
    });
    $deferred = new DeferredDispatcher(fn () => usleep(20000), budgetMs: $budget, sendAddressRefresh: fn ($d, $deadline) => $this->action->execute($d, $this->client, $deadline));
    $deferred->dispatch(Delivery::make(Operation::AssertLoggedIn, 'sess_test'));
    $this->action->dispatch($deferred);
    $deferred->drain();
    $state = $this->store->read($scope);
    expect($this->wire->requests)->toBe([])->and($state['stage'])->toBe($stage)
        ->and($state['lease'])->toBe(0)->and($state)->not->toHaveKey('owner');
    $this->action->dispatch($this->queue);
    $old = $this->queue->deliveries[0];
    $this->store->update($scope, function (array &$state) {
        $state['lease'] = 0;
    });
    expect($this->action->dispatch($this->queue))->toBeTrue();
    $successor = $this->store->read($scope);
    $this->action->execute($old, $this->client, hrtime(true));
    expect($this->store->read($scope))->toBe($successor)->and($this->wire->requests)->toBe([]);
})->with(['exhausted' => 1, 'reserve only' => 65]);

test('unchanged verification bounds state updates and reads of parent nodes', function () {
    $rows = [];
    $expiry = time() + 900;
    for ($i = 0; $i < 32768; $i++) {
        $rows[] = ['block_address', long2ip(0x08000000 + $i), $expiry];
    }
    usort($rows, fn ($a, $b) => strcmp($a[1], $b[1]));
    $this->wire->publish($rows);
    $store = new ObservedAddressStore($this->store);
    $action = new RefreshAddressListsAction($this->cfg, $store);
    expect($action->blocking($this->client))->toBeTrue();
    $store->reads = [];
    $store->updates = 0;
    expect($action->blocking($this->client))->toBeTrue()
        ->and($store->updates)->toBeLessThan(25)
        // 256 leaves, two branches, one root and at most two ancestor rereads per boundary.
        ->and($store->reads['hosts'])->toBeGreaterThanOrEqual(259)->toBeLessThanOrEqual(265);
});

test('blocking checks the absolute expiry after the last maintenance batch', function () {
    $store = new ObservedAddressStore($this->store);
    $scope = $this->cfg->enforcementScope();
    $this->store->update($scope, function (array &$state) {
        $state = ['active' => ['manifest' => ['expires_at' => time() + 1]], 'retired' => ['old' => true], 'finishing' => true];
    });
    $store->pruneHook = function () use ($scope) {
        $expiry = $this->store->read($scope)['active']['manifest']['expires_at'];
        usleep(max(0, (int) (($expiry - microtime(true)) * 1000000)) + 10000);
    };
    expect((new RefreshAddressListsAction($this->cfg, $store))->blocking($this->client))->toBeFalse()
        ->and($this->wire->requests)->toBe([])->and($this->store->read($scope)['retired'])->toBe([]);
});
