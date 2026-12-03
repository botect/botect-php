<?php

declare(strict_types=1);

use Botect\Botect;
use Botect\ClientIp;
use Botect\Configuration;
use Botect\Storage\MemoryAddressListStore;
use Botect\Support\AddressListIndex;
use Botect\Support\IpRangeSet;

require_once __DIR__.'/../AddressListFixtures.php';

test('published canonical hash vectors survive validation and compilation', function () {
    $empty = <<<'JSON'
{"schema_version":1,"status":"ok","version":"7d7e75c3561fddeff5cf1a0904ed78f080c49c081ec9528a1947d522efbba445","generated_at":1899999000,"refresh_after":1899999300,"expires_at":1900000800,"page_count":0,"counts":{"block_addresses":0,"challenge_addresses":0,"farm_ranges":0,"crawler_cidrs":0,"trusted_ranges":0}}
JSON;
    $raw = <<<'JSONL'
["block_address","2606:4700::1111",1900000000]
["block_address","8.8.8.8",1900000000]
["challenge_address","8.8.8.8",1900000060]
["farm_range","9.9.9.0/24",1900000060]
["crawler_cidr","1.1.1.1"]
["trusted_range","00000000000000000000ffff08080800","00000000000000000000ffff080808ff",null]
["trusted_range","00000000000000000000ffff08080808","00000000000000000000ffff08080808",1900000060]
JSONL;
    $wire = new AddressListFixtureTransport;
    $store = new MemoryAddressListStore;
    $cfg = new Configuration('site', 'secret', addressListsEnabled: true);
    $sdk = Botect::create($cfg, transport: $wire, addressListStore: $store);
    expect($wire->manifest['version'])->toBe(json_decode($empty)->version)->and($sdk->refreshAddressLists())->toBeTrue();
    $wire->publish(array_map(fn ($line) => json_decode($line, true), explode("\n", $raw)));
    expect($wire->manifest['version'])->toBe('6fe3a98608f2176a397267f66c0167a43031eb6409007e05e9b30925c9f6e496')
        ->and(array_values($wire->manifest['counts']))->toBe([2, 1, 1, 1, 2])->and($sdk->refreshAddressLists())->toBeTrue();
    $roots = $store->read($cfg->enforcementScope())['active']['roots'];
    $index = new AddressListIndex($store, $cfg->enforcementScope());
    $ip = IpRangeSet::address('::ffff:8.8.8.8');
    expect($index->lookup($roots['hosts'], 'hosts', $ip, 1899999999))->toBe('block_address')
        ->and($index->lookup($roots['hosts'], 'hosts', $ip, 1900000000))->toBe('challenge_address')
        ->and($index->lookup($roots['hosts'], 'hosts', $ip, 1900000060))->toBeNull()
        ->and($index->lookup($roots['exemptions'], 'exemptions', $ip, 1900000061))->toBe('exempt');
    foreach (['9.9.9.0', '9.9.9.255'] as $address) {
        expect($index->lookup($roots['farms'], 'farms', IpRangeSet::address($address), 1900000000))->toBe('farm_range');
    }
    expect($index->lookup($roots['farms'], 'farms', IpRangeSet::address('9.9.10.0'), 1900000000))->toBeNull()
        ->and($index->lookup($roots['exemptions'], 'exemptions', IpRangeSet::address('1.1.1.2'), 1900000000))->toBeNull()
        ->and($index->lookup($roots['hosts'], 'hosts', IpRangeSet::address('2606:4700::1111'), 1899999999))->toBe('block_address');
});

test('leading zero prefixes retain raw hash bytes and compile only for address lists', function () {
    $wire = new AddressListFixtureTransport([['farm_range', '9.9.9.0/0024', 1900000060], ['crawler_cidr', '9.9.9.0/0032']]);
    $cfg = new Configuration('site', 'secret', addressListsEnabled: true);
    $store = new MemoryAddressListStore;
    $sdk = Botect::create($cfg, transport: $wire, addressListStore: $store);
    expect($wire->manifest['version'])->toBe(hash('sha256', "botect-address-lists-v1\n".'["farm_range","9.9.9.0/0024",1900000060]'."\n".'["crawler_cidr","9.9.9.0/0032"]'."\n"))
        ->and($sdk->refreshAddressLists())->toBeTrue()->and(fn () => IpRangeSet::cidr('9.9.9.0/0024'))->toThrow(InvalidArgumentException::class);
    $roots = $store->read($cfg->enforcementScope())['active']['roots'];
    $index = new AddressListIndex($store, $cfg->enforcementScope());
    expect($index->lookup($roots['farms'], 'farms', IpRangeSet::address('9.9.9.255'), 1900000000))->toBe('farm_range')
        ->and($index->lookup($roots['exemptions'], 'exemptions', IpRangeSet::address('9.9.9.0'), 1900000000))->toBe('exempt');
});

test('ineligible requests touch no address-list storage', function (?string $ip, ?bool $login, bool $inferred, bool $enabled) {
    $store = new ObservedAddressStore(new MemoryAddressListStore);
    $sdk = Botect::create(new Configuration('site', 'secret', addressListsEnabled: $enabled), addressListStore: $store);
    expect($sdk->matchAddressList($ip === null ? null : new ClientIp($ip, 'resolver', $inferred), $login)->action)->toBe('allow')
        ->and($store->states)->toBe(0);
})->with([
    [null, false, false, true], ['8.8.8.8', null, false, true], ['8.8.8.8', true, false, true], ['8.8.8.8', false, true, true],
    ['8.8.8.8', false, false, false], ['::ffff:100.64.0.1', false, false, true], ['203.0.113.1', false, false, true],
    ['224.0.0.1', false, false, true], ['ff00::1', false, false, true], ['2001:db8::1', false, false, true], ['3fff::1', false, false, true],
]);

test('warm lookups bound each descent and read exemptions only on hits', function (int $size) {
    $store = new ObservedAddressStore(new MemoryAddressListStore);
    $expiry = time() + 3600;
    $records = [];
    for ($i = 0; $i < $size; $i++) {
        $records[] = ['block_address', long2ip(0x08000000 + $i), $expiry];
    }
    usort($records, fn ($a, $b) => strcmp($a[1], $b[1]));
    $ranges = [];
    for ($i = 0; $i < 150; $i++) {
        $ranges[] = ['farm_range', long2ip(0x09000000 + 2 * $i).'/32', $expiry];
    }
    usort($ranges, fn ($a, $b) => strcmp($a[1], $b[1]));
    $wire = new AddressListFixtureTransport([...$records, ...$ranges, ['crawler_cidr', '9.0.0.0']]);
    unset($records,$ranges);
    $sdk = Botect::create(new Configuration('site', 'secret', addressListsEnabled: true), transport: $wire, addressListStore: $store);
    expect($sdk->refreshAddressLists())->toBeTrue();
    foreach ([
        ['9.0.0.1', 'allow', ['hosts' => 3, 'farms' => 2]],
        ['9.0.0.2', 'challenge', ['hosts' => 3, 'farms' => 2, 'exemptions' => 1]],
        ['9.0.0.0', 'allow', ['hosts' => 3, 'farms' => 2, 'exemptions' => 1]],
        ['::ffff:8.0.0.1', 'block', ['hosts' => 3, 'exemptions' => 1]],
    ] as [$ip,$action,$reads]) {
        $store->reads = [];
        $store->states = 0;
        expect($sdk->matchAddressList(new ClientIp($ip, 'resolver'), false)->action)->toBe($action)
            ->and($store->reads)->toBe($reads)->and($store->states)->toBe(1)
            ->and($store->states + array_sum($store->reads))->toBe(1 + array_sum($reads));
    }
})->with([30000, 300000]);

test('inclusive overlaps retain the maximum deadline through the IPv6 upper boundary', function () {
    $rows = [['fffffffffffffffffffffffffffffffa', str_repeat('f', 32), 99, 0], ['fffffffffffffffffffffffffffffffc', str_repeat('f', 32), 100, 0]];
    expect(AddressListIndex::run($rows))->toBe([
        [$rows[0][0], 'fffffffffffffffffffffffffffffffb', 99, 0], [$rows[1][0], $rows[1][1], 100, 0],
    ])->and(AddressListIndex::step(str_repeat('f', 32), 1))->toBeNull();
});

test('an expired exact host falls back to a live overlapping farm range', function () {
    $now = time();
    $wire = new AddressListFixtureTransport([['block_address', '8.8.8.8', $now - 1], ['farm_range', '8.8.8.0/24', $now + 60]]);
    $wire->manifest['generated_at'] = $now - 120;
    $wire->manifest['refresh_after'] = $now + 180;
    $wire->manifest['expires_at'] = $now + 1680;
    $sdk = Botect::create(new Configuration('site', 'secret', addressListsEnabled: true), transport: $wire);
    expect($sdk->refreshAddressLists())->toBeTrue()
        ->and($sdk->matchAddressList(new ClientIp('8.8.8.8', 'request'), false)->reason)->toBe('farm_range');
});
