<?php

declare(strict_types=1);

use Botect\Actions\RefreshAddressListsAction;
use Botect\ApiClient;
use Botect\Botect;
use Botect\ClientIp;
use Botect\Configuration;
use Botect\Exceptions\DeliveryException;
use Botect\Http\Response;
use Botect\Laravel\LaravelAddressListStore;
use Botect\Storage\FileAddressListStore;
use Botect\Storage\FileSpool;
use Botect\Storage\MemoryAddressListStore;
use Botect\Storage\MemoryVerdictCache;
use Botect\Testing\FakeDispatcher;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Carbon;

require_once __DIR__.'/../AddressListFixtures.php';

/** Model the cache drivers' observable read and write results. */
class AddressListTestCache extends ArrayStore
{
    public string $driver = 'cache';

    private array $expirations = [];

    public int $unchangedPuts = 0;

    public function put($key, $value, $seconds)
    {
        if ($this->driver === 'mysql') {
            $expiration = Carbon::now()->timestamp + $seconds;
            if (($this->expirations[$key] ?? null) === $expiration && parent::get($key) === $value) {
                $this->unchangedPuts++;

                return false;
            }
            $this->expirations[$key] = $expiration;
        }

        return parent::put($key, $value, $seconds);
    }

    public function get($key)
    {
        $value = parent::get($key);

        return $this->driver === 'redis-typed' && is_numeric($value) && is_finite((float) $value) ? (string) $value : $value;
    }

    public function keys(): array
    {
        return array_keys($this->storage);
    }
}

/** Where the Laravel store keeps a scope's state, or one of its directories. */
function listKey(string $scope, ?string $directory = null): string
{
    return 'botect:lists:v2:'.substr(hash('sha256', $directory === null ? $scope : $scope.':'.$directory), 0, 40);
}

beforeEach(function () {
    $this->path = sys_get_temp_dir().'/botect-address-test-'.bin2hex(random_bytes(8));
});
afterEach(function () {
    if (is_dir($this->path)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->path);
    }
});

test('stores fence publication, reuse verified exemptions, isolate credentials and repair damaged nodes', function (string $driver) {
    $backend = new AddressListTestCache;
    $backend->driver = $driver;
    $store = match ($driver) {
        'file' => new FileAddressListStore($this->path),
        'cache', 'redis-typed', 'mysql' => new LaravelAddressListStore(new Repository($backend)),
        'memory' => new MemoryAddressListStore,
    };
    $cfg = new Configuration('site', 'secret', addressListsEnabled: true);
    $scope = $cfg->enforcementScope();
    $wire = new AddressListFixtureTransport([['block_address', '8.8.8.8', time() + 500], ['crawler_cidr', '1.1.1.1']]);
    $queue = new FakeDispatcher;
    $sdk = new Botect($cfg, $queue, new MemoryVerdictCache, $wire, addressListStore: $store);
    $ip = new ClientIp('8.8.8.8', 'resolver');
    expect($sdk->refreshAddressLists())->toBeTrue();
    $before = $store->read($scope)['active'];
    $store->update($scope, function (array &$state) use ($sdk, $ip) {
        expect($sdk->matchAddressList($ip, false)->action)->toBe('block');
    });
    $other = Botect::create(new Configuration('site', 'rotated', addressListsEnabled: true), transport: $wire, addressListStore: $store);
    expect($other->matchAddressList($ip, false)->action)->toBe('allow');
    $wire->publish([['challenge_address', '8.8.8.8', time() + 500], ['crawler_cidr', '1.1.1.1']]);
    expect($sdk->refreshAddressLists())->toBeTrue()->and($sdk->refreshAddressLists())->toBeTrue()->and($sdk->refreshAddressLists())->toBeTrue();
    $roots = $store->read($scope)['active']['roots'];
    expect($roots['exemptions'])->toBe($before['roots']['exemptions'])->and($sdk->matchAddressList($ip, false)->action)->toBe('challenge');
    $old = $before['roots']['hosts'];
    expect($store->get($scope, $old['directory'], $old['digest']))->toBeNull();
    $root = $roots['hosts'];
    $store->put($scope, $root['directory'], $root['digest'], 'damaged');
    expect($sdk->matchAddressList($ip, false)->action)->toBe('allow')->and($store->read($scope))->not->toHaveKey('active');
    $n = count($wire->requests);
    expect($sdk->refreshAddressLists())->toBeTrue()->and($wire->requests[$n][1])->toEndWith('/address-lists')
        ->and($sdk->matchAddressList($ip, false)->action)->toBe('challenge');
    if ($driver === 'file') {
        $root = $store->read($scope)['active']['roots']['hosts'];
        $path = $this->path.'/'.$scope.'/'.$root['directory'];
        expect(fileperms($path) & 0777)->toBe(0700)->and(fileperms($path.'/'.$root['digest']) & 0777)->toBe(0600);
        unlink($path.'/'.$root['digest']);
        expect($sdk->matchAddressList($ip, false)->action)->toBe('allow');
    }
})->with(['memory', 'file', 'cache', 'redis-typed', 'mysql']);

test('an interrupted compiler resumes from its persisted cursor, and a superseded worker cannot publish', function () {
    $store = new ObservedAddressStore(new MemoryAddressListStore);
    $cfg = new Configuration('site', 'secret', addressListsEnabled: true);
    $wire = new AddressListFixtureTransport([['block_address', '8.8.8.8', time() + 500]]);
    $client = new ApiClient($cfg, $wire);
    $refresh = new RefreshAddressListsAction($cfg, $store);
    $queue = new FakeDispatcher;
    $refresh->dispatch($queue);
    $store->writeHook = static function ($dir, $key) use ($store) {
        if (str_starts_with($key, 'cursor-')) {
            $store->writeHook = null;
            usleep(120000);
        }
    };
    expect($refresh->execute($queue->deliveries[0], $client, hrtime(true) + 200000000))->toBeNull()
        ->and($store->read($cfg->enforcementScope())['stage'])->toHaveKey('cursor');
    $refresh->dispatch($queue);
    expect($refresh->execute($queue->deliveries[1], $client))->toBeTrue()->and($wire->requests)->toHaveCount(2);
    $old = $store->read($cfg->enforcementScope())['active'];
    $refresh->dispatch($queue);
    $wire->intercept = function () use ($store, $cfg, $refresh, $queue) {
        $store->update($cfg->enforcementScope(), function (array &$s) {
            $s['lease'] = 0;
        });
        $refresh->dispatch($queue);

        return new Response(401, '');
    };
    expect($refresh->execute($queue->deliveries[2], $client))->toBeFalse()->and($store->read($cfg->enforcementScope())['active'])->toBe($old);
});

test('refused address dispatch backs off five seconds and memory never lazily enqueues', function () {
    $store = new MemoryAddressListStore;
    $cfg = new Configuration('site', 'secret', addressListsEnabled: true);
    $wire = new AddressListFixtureTransport;
    $queue = new FakeDispatcher;
    $sdk = new Botect($cfg, $queue, new MemoryVerdictCache, $wire, addressListStore: $store);
    $sdk->matchAddressList(new ClientIp('8.8.8.8', 'request'), false);
    expect($queue->deliveries)->toBe([]);
    $queue->accept = false;
    expect($sdk->dispatchAddressListRefresh())->toBeFalse()->and($store->read($cfg->enforcementScope())['backoff'])->toBeGreaterThanOrEqual(time() + 4);
});

test('block action and private-key checks preserve legacy positional logger and factory calls', function () {
    expect(fn () => new Configuration('site', addressListsEnabled: true))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Configuration('site', addressListBlockAction: 'deny'))->toThrow(InvalidArgumentException::class);
    $cfg = new Configuration('site', 'secret', addressListsEnabled: true, addressListBlockAction: 'challenge');
    $copy = $cfg->withTimeouts(50, 500);
    expect($copy->addressListsEnabled)->toBeTrue()->and($copy->addressListBlockAction)->toBe('challenge');
    $sdk = Botect::create(new Configuration('site'), null, new AddressListFixtureTransport, 'deferred', null, null, fn () => null);
    expect($sdk->refreshAddressLists())->toBeFalse()->and($sdk->dispatchAddressListRefresh())->toBeFalse();
});

test('spool delays a transient retry and retains the original refresh envelope', function () {
    $cfg = new Configuration('site', 'secret', addressListsEnabled: true);
    $store = new FileAddressListStore($this->path.'/address-lists');
    $spool = new FileSpool($this->path.'/spool');
    $wire = new AddressListFixtureTransport;
    $wire->intercept = fn () => new Response(503, 'retry');
    $sdk = new Botect($cfg, $spool, new MemoryVerdictCache, $wire, addressListStore: $store);
    expect($sdk->dispatchAddressListRefresh())->toBeTrue();
    $job = glob($this->path.'/spool/*.json')[0];
    $envelope = json_decode(file_get_contents($job), true)['delivery'];
    expect($sdk->flush()->retried)->toBe(1);
    $queued = json_decode(file_get_contents($job), true);
    expect($queued['available_at'])->toBeGreaterThanOrEqual(time() + 29)->and($queued['delivery'])->toBe($envelope);
});

test('plain PHP persistent stores warm lazily after the response and share the published roots', function () {
    $cfg = new Configuration('site', 'secret', addressListsEnabled: true);
    $wire = new AddressListFixtureTransport([['block_address', '8.8.8.8', time() + 600]]);
    $sdk = Botect::create($cfg, $this->path, $wire);
    $ip = new ClientIp('8.8.8.8', 'request');
    expect($sdk->matchAddressList($ip, false)->action)->toBe('allow')->and($wire->requests)->toBe([])
        ->and($sdk->sendPending()->sent)->toBe(1)->and($wire->requests)->toHaveCount(2);
    $next = Botect::create($cfg, $this->path, $wire);
    expect($next->matchAddressList($ip, false)->action)->toBe('block')->and($next->sendPending()->sent)->toBe(0);
});

test('a damaged persistent pointer fails open and the next worker rebuilds from the full manifest', function () {
    $config = new Configuration('site', 'secret', addressListsEnabled: true);
    $wire = new AddressListFixtureTransport([['block_address', '8.8.8.8', time() + 180]]);
    $sdk = Botect::create($config, $this->path, $wire);
    expect($sdk->refreshAddressLists())->toBeTrue();
    file_put_contents($this->path.'/address-lists/'.$config->enforcementScope().'/state.json', 'broken');
    $ip = new ClientIp('8.8.8.8', 'request');
    expect($sdk->matchAddressList($ip, false)->action)->toBe('allow')->and($sdk->sendPending()->sent)->toBe(1)
        ->and($wire->requests[2][1])->toEndWith('/address-lists')->and($sdk->matchAddressList($ip, false)->action)->toBe('block');
});

test('Laravel publication skips unchanged state and rejects an obsolete revision or lock', function (bool $expireLock, string $driver) {
    $backend = new AddressListTestCache;
    $backend->driver = $driver;
    $cache = new Repository($backend);
    $store = new LaravelAddressListStore($cache);
    $key = listKey('scope');
    $cache->put($key, ['value' => 'legacy']);
    $store->update('scope', fn (array &$state) => $state['value']);
    expect($cache->get($key))->toBe(['value' => 'legacy']);
    $store->update('scope', function (array &$state) {
        $state['value'] = 'first';
    });
    expect($store->read('scope')['revision'])->toBe(1);
    try {
        expect(fn () => $store->update('scope', function (array &$state) use ($expireLock, $cache, $key, $store) {
            $state['value'] = 'stale';
            if ($expireLock) {
                Carbon::setTestNow(now()->addSeconds(31));
                $store->update('scope', function (array &$fresh) {
                    $fresh['value'] = 'successor';
                });
            } else {
                // Exercise the independent revision check while the original lock is still owned.
                $cache->put($key, ['value' => 'successor', 'revision' => 2]);
            }
        }))->toThrow(RuntimeException::class, 'Address-list state write failed.');
        expect($store->read('scope'))->toBe(['value' => 'successor', 'revision' => 2]);
    } finally {
        Carbon::setTestNow();
    }
})->with([true, false])->with(['cache', 'redis-typed', 'mysql']);

test('Laravel cache writes text-safe artifacts and prunes staged and retired keys', function (bool $nativeTouch, string $driver) {
    $backend = new class extends AddressListTestCache
    {
        public bool $nativeTouch;

        public int $touches = 0;

        public function put($key, $value, $seconds)
        {
            expect(preg_match('//u', serialize($value)))->toBe(1);

            return parent::put($key, $value, $seconds);
        }

        public function touch($key, $seconds)
        {
            $this->touches++;
            if (! $this->nativeTouch || $this->get($key) === null) {
                return false;
            }

            return parent::put($key, $this->get($key), $seconds);
        }
    };
    $backend->driver = $driver;
    $backend->nativeTouch = $nativeTouch;
    $cache = new Repository($backend);
    $store = new LaravelAddressListStore($cache);
    $cfg = new Configuration('site', 'secret', addressListsEnabled: true);
    $scope = $cfg->enforcementScope();
    $prefix = listKey($scope);
    $expiry = time() + 900;
    $wire = new AddressListFixtureTransport([['block_address', '8.8.8.8', $expiry], ['crawler_cidr', '1.1.1.1']]);
    $action = new RefreshAddressListsAction($cfg, $store);
    $client = new ApiClient($cfg, $wire);
    expect($action->blocking($client))->toBeTrue();
    $first = $store->read($scope)['active']['roots'];
    $wire->publish([['challenge_address', '8.8.8.8', $expiry], ['crawler_cidr', '1.1.1.1']]);
    expect($action->blocking($client))->toBeTrue();
    $roots = $store->read($scope)['active']['roots'];
    expect($roots['exemptions'])->toBe($first['exemptions']);
    $expected = [$prefix];
    foreach ([$roots['hosts'], $roots['exemptions']] as $root) {
        $dir = listKey($scope, $root['directory']);
        array_push($expected, $dir.':'.$root['digest'], $dir.':inventory', $dir.':inventory-0');
        expect(hash('sha256', $store->get($scope, $root['directory'], $root['digest'])))->toBe($root['digest']);
    }
    expect($backend->keys())->toEqualCanonicalizing($expected);
    if (method_exists($cache, 'touch')) {
        expect($backend->touches)->toBeGreaterThan(0);
    }
    $root = $roots['hosts'];
    $cache->put(listKey($scope, $root['directory']).':'.$root['digest'], "0:YWJj\n");
    expect($store->get($scope, $root['directory'], $root['digest']))->toBeNull();
    $wire->publish([['block_address', '9.9.9.9', $expiry]]);
    $wire->intercept = function ($url, $data) {
        if (! isset($data['records'])) {
            return null;
        }
        $data['records'][0][2]++;

        return new Response(200, json_encode($data, JSON_THROW_ON_ERROR));
    };
    expect(fn () => $action->blocking($client))->toThrow(DeliveryException::class);
    expect($backend->keys())->toBe([$prefix]);
})->with([true, false])->with(['cache', 'redis-typed', 'mysql']);

test('file maintenance reclaims only unreferenced builds in bounded batches', function () {
    $store = new FileAddressListStore($this->path);
    $cfg = new Configuration('site', 'secret', addressListsEnabled: true);
    $scope = $cfg->enforcementScope();
    $action = new RefreshAddressListsAction($cfg, $store);
    $wire = new AddressListFixtureTransport([['block_address', '8.8.8.8', time() + 90]]);
    $client = new ApiClient($cfg, $wire);
    expect($action->blocking($client))->toBeTrue();
    $root = $store->read($scope)['active']['roots']['hosts'];
    $orphan = str_repeat('a', 32);
    for ($i = 0; $i < 65; $i++) {
        $store->put($scope, $orphan, 'page-'.$i, 'old');
    }
    $stage = str_repeat('b', 32);
    $store->update($scope, function (array &$state) use ($stage) {
        $state['stage'] = ['directory' => $stage, 'phase' => 'reconcile'];
    });
    $store->put($scope, $stage, 'page-0', 'in progress');
    expect($store->update($scope, fn ($state) => $store->reconcile($scope, $state)))->toBeFalse()
        ->and(glob($this->path.'/'.$scope.'/'.$orphan.'/*'))->toHaveCount(33)
        ->and($store->get($scope, $stage, 'page-0'))->toBe('in progress');
    $wire->intercept = function () use ($store, $scope, $stage) {
        expect($store->read($scope)['stage']['directory'])->toBe($stage)
            ->and($store->get($scope, $stage, 'page-0'))->toBe('in progress');

        return null;
    };
    expect($action->blocking($client))->toBeTrue()->and(is_dir($this->path.'/'.$scope.'/'.$orphan))->toBeFalse()
        ->and($store->get($scope, $root['directory'], $root['digest']))->not->toBeNull();
});

test('Laravel retirement resumes by inventory page even when an artifact is already missing', function (string $driver) {
    $backend = new AddressListTestCache;
    $backend->driver = $driver;
    $cache = new Repository($backend);
    $store = new LaravelAddressListStore($cache);
    $prefix = listKey('scope', 'build').':';
    for ($i = 0; $i < 130; $i++) {
        $store->put('scope', 'build', 'run-'.$i, "\xFF\x00");
    }
    expect($cache->get($prefix.'inventory'))->toBe($driver === 'redis-typed' ? '2' : 2);
    $cache->forget($prefix.'run-129');
    expect($store->prune('scope', 'build'))->toBeFalse()
        ->and($cache->get($prefix.'run-128'))->toBeNull()
        ->and($store->get('scope', 'build', 'run-127'))->toBe("\xFF\x00");
    $next = new LaravelAddressListStore($cache);
    expect($next->prune('scope', 'build'))->toBeFalse()->and($next->prune('scope', 'build'))->toBeTrue()
        ->and($cache->has($prefix.'run-0'))->toBeFalse()->and($cache->has($prefix.'inventory'))->toBeFalse();
    expect($backend->keys())->toBe([]);
})->with(['cache', 'redis-typed', 'mysql']);

test('invalid inventory counters end retirement without decrementing or indexing a page', function (mixed $invalid) {
    $backend = new AddressListTestCache;
    $cache = new Repository($backend);
    $store = new LaravelAddressListStore($cache);
    $head = listKey('scope', 'old').':inventory';
    $cache->put($head, $invalid);
    expect(fn () => $store->put('scope', 'old', 'page', 'bytes'))->toThrow(UnexpectedValueException::class)
        ->and($store->prune('scope', 'old'))->toBeTrue()->and($backend->keys())->toBe([]);
})->with([[-1], ['-1'], ['00'], ['+1'], ['1.0'], [' 2'], ['1e2'], [true], [2.5], [[]], [(string) PHP_INT_MAX.'0']]);

test('blocking stops after one empty inventory page and can resume', function () {
    $backend = new AddressListTestCache;
    $backend->driver = 'redis-typed';
    $cache = new Repository($backend);
    $store = new LaravelAddressListStore($cache);
    $cfg = new Configuration('site', 'secret', addressListsEnabled: true);
    $scope = $cfg->enforcementScope();
    $wire = new AddressListFixtureTransport;
    $client = new ApiClient($cfg, $wire);
    $action = new RefreshAddressListsAction($cfg, $store);
    expect($action->blocking($client))->toBeTrue();
    $requests = count($wire->requests);
    $store->update($scope, function (array &$state) {
        $state['retired'] = ['retired' => true];
        $state['finishing'] = true;
    });
    $head = listKey($scope, 'retired').':inventory';
    $cache->put($head, 2);
    expect($action->blocking($client))->toBeFalse()->and($cache->get($head))->toBe('1')
        ->and($store->read($scope)['lease'])->toBe(0)
        ->and($action->blocking($client))->toBeFalse()->and($cache->get($head))->toBe('0')
        ->and($action->blocking($client))->toBeTrue()->and($cache->has($head))->toBeFalse()
        ->and($store->read($scope)['retired'])->toBe([])->and($wire->requests)->toHaveCount($requests);
});

test('blocking finishes retirement and publishes a complete list with driver-specific cache replies', function (string $driver, int $count) {
    $backend = new AddressListTestCache;
    $backend->driver = $driver;
    $cache = new Repository($backend);
    $store = new LaravelAddressListStore($cache);
    $cfg = new Configuration('site', 'secret', addressListsEnabled: true);
    $scope = $cfg->enforcementScope();
    $prefix = listKey($scope);
    $hosts = [];
    $until = time() + 900;
    for ($i = 0; $i < $count; $i++) {
        $hosts[] = ['block_address', long2ip(0x08000000 + $i), $until];
    }
    usort($hosts, fn ($a, $b) => strcmp($a[1], $b[1]));
    $wire = new AddressListFixtureTransport($hosts);
    $action = new RefreshAddressListsAction($cfg, $store);
    expect($action->blocking(new ApiClient($cfg, $wire)))->toBeTrue();
    expect($wire->requests)->toHaveCount(1 + (int) ceil($count / 8192));
    $state = $store->read($scope);
    expect($state['retired'])->toBe([])->and($state)->not->toHaveKey('finishing');
    $directory = listKey($scope, $state['active']['roots']['hosts']['directory']).':';
    foreach ($backend->keys() as $key) {
        expect($key === $prefix || str_starts_with($key, $directory))->toBeTrue();
    }
})->with([['redis-typed', 2000], ['mysql', 8193]]);

test('identical artifact writes succeed without rewriting the inventory head or full page', function () {
    $backend = new AddressListTestCache;
    $backend->driver = 'mysql';
    $store = new LaravelAddressListStore(new Repository($backend));
    Carbon::setTestNow(Carbon::now());
    try {
        for ($i = 0; $i < 64; $i++) {
            $store->put('scope', 'build', 'run-'.$i, 'bytes');
        }
        expect($backend->unchangedPuts)->toBe(0);
        $store->put('scope', 'build', 'run-0', 'bytes');
        expect($backend->unchangedPuts)->toBe(1)
            ->and($store->get('scope', 'build', 'run-0'))->toBe('bytes')
            ->and($store->prune('scope', 'build'))->toBeTrue()
            ->and($backend->keys())->toBe([]);
    } finally {
        Carbon::setTestNow();
    }
});

test('a false state put succeeds only when the complete intended state can be read back', function (bool $persist) {
    $backend = new class extends ArrayStore
    {
        public bool $persist;

        public function put($key, $value, $seconds)
        {
            if ($this->persist) {
                parent::put($key, $value, $seconds);
            }

            return false;
        }
    };
    $backend->persist = $persist;
    $store = new LaravelAddressListStore(new Repository($backend));
    $update = fn () => $store->update('scope', function (array &$state) {
        $state['value'] = 'published';

        return true;
    });
    if ($persist) {
        expect($update())->toBeTrue()->and($store->read('scope'))->toBe(['value' => 'published', 'revision' => 1]);
    } else {
        expect($update)->toThrow(RuntimeException::class, 'Address-list cache write failed.')
            ->and($store->read('scope'))->toBe([]);
    }
})->with([true, false]);

test('every name fits a MySQL cache table with room for the application prefix', function () {
    $backend = new class extends ArrayStore
    {
        public array $names = [];

        public function put($key, $value, $seconds)
        {
            $this->names[] = $key;

            return parent::put($key, $value, $seconds);
        }

        public function lock($name, $seconds = 0, $owner = null)
        {
            $this->names[] = $name;

            return parent::lock($name, $seconds, $owner);
        }
    };
    $cfg = new Configuration('site', 'secret', addressListsEnabled: true);
    $wire = new AddressListFixtureTransport([['block_address', '8.8.8.8', time() + 900], ['crawler_cidr', '1.1.1.1']]);

    expect((new RefreshAddressListsAction($cfg, new LaravelAddressListStore(new Repository($backend))))->blocking(new ApiClient($cfg, $wire)))->toBeTrue();

    // cache.key is varchar(191); applications add their own prefix to every name.
    expect(max(array_map('strlen', $backend->names)))->toBeLessThanOrEqual(121);
});
