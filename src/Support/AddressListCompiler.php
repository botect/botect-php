<?php

declare(strict_types=1);

namespace Botect\Support;

use Botect\Contracts\AddressListStore;
use HashContext;

/** All cursors are serializable. A step processes one input batch, merge block or tree leaf. */
final readonly class AddressListCompiler
{
    private AddressListIndex $index;

    public function __construct(private AddressListStore $store, private string $scope, private string $directory)
    {
        $this->index = new AddressListIndex($store, $scope);
    }

    public function save(string $key, string $bytes): void
    {
        $this->store->put($this->scope, $this->directory, $key, hash('sha256', $bytes, true).$bytes);
    }

    public function load(string $key): string
    {
        $data = $this->store->get($this->scope, $this->directory, $key);
        AddressListFormat::require(is_string($data) && hash_equals(substr($data, 0, 32), hash('sha256', substr($data, 32), true)));

        return substr($data, 32);
    }

    public static function begin(): array
    {
        $hash = hash_init('sha256');
        hash_update($hash, AddressListFormat::PREFIX);

        return ['phase' => 'input', 'page' => 0, 'offset' => 0, 'hash' => base64_encode(serialize($hash)),
            'exemptionHash' => base64_encode(serialize(hash_init('sha256'))), 'previous' => null,
            'counts' => array_fill_keys(array_values(AddressListFormat::COUNTS), 0), 'runs' => ['hosts' => 0, 'farms' => 0, 'exemptions' => 0],
            'roots' => [], 'kind' => 'hosts', 'level' => 0, 'pair' => 0, 'output' => 0];
    }

    public function step(array &$cursor, array $manifest, ?array $previous): bool
    {
        match ($cursor['phase']) {
            'input' => $this->input($cursor, $manifest, $previous),
            'merge' => $this->merge($cursor),
            'tree' => $this->tree($cursor),
        };

        return $cursor['phase'] === 'done';
    }

    private function hashContext(string $encoded): HashContext
    {
        return unserialize(base64_decode($encoded, true), ['allowed_classes' => [HashContext::class]]);
    }

    private function input(array &$cursor, array $manifest, ?array $previous): void
    {
        $hash = $this->hashContext($cursor['hash']);
        $exemptions = $this->hashContext($cursor['exemptionHash']);
        if ($cursor['page'] === $manifest['page_count']) {
            AddressListFormat::require($cursor['counts'] === $manifest['counts'] && hash_equals($manifest['version'], hash_final($hash)));
            $cursor['exemptionDigest'] = hash_final($exemptions);
            if (($previous['exemptionDigest'] ?? null) === $cursor['exemptionDigest']) {
                $cursor['reuse'] = $previous['roots']['exemptions'];
            }
            $cursor['phase'] = 'merge';

            return;
        }
        $records = json_decode($this->load('page-'.$cursor['page']), false, 32, JSON_THROW_ON_ERROR);
        $groups = [];
        foreach (array_slice($records, $cursor['offset'], 512) as $record) {
            $interval = AddressListFormat::interval($record);
            AddressListFormat::require(AddressListFormat::follows($record, $cursor['previous']));
            $cursor['previous'] = $record;
            $cursor['counts'][AddressListFormat::COUNTS[$record[0]]]++;
            $kind = AddressListFormat::group($record[0]);
            $groups[$kind][] = $interval;
            $line = AddressListFormat::line($record);
            hash_update($hash, $line);
            if ($kind === 'exemptions') {
                hash_update($exemptions, $line);
            }
        }
        foreach ($groups as $kind => $rows) {
            $base = $kind.'-0-'.$cursor['runs'][$kind]++;
            $blocks = array_chunk(AddressListIndex::run($rows), AddressListIndex::FANOUT);
            foreach ($blocks as $number => $block) {
                $this->save($base.'-'.$number, json_encode($block, JSON_THROW_ON_ERROR));
            }
            $this->save($base.'-'.count($blocks), '[]');
        }
        $cursor['hash'] = base64_encode(serialize($hash));
        $cursor['exemptionHash'] = base64_encode(serialize($exemptions));
        $cursor['offset'] += 512;
        if ($cursor['offset'] >= count($records)) {
            $cursor['page']++;
            $cursor['offset'] = 0;
        }
    }

    /** Sequential run reader. Loaded blocks are invocation-local. */
    private function row(string $run, int &$position, array &$buffers): ?array
    {
        $key = $run.'-'.intdiv($position, AddressListIndex::FANOUT);
        $buffers[$key] ??= json_decode($this->load($key), true, 16, JSON_THROW_ON_ERROR);
        $row = $buffers[$key][$position % AddressListIndex::FANOUT] ?? null;
        if ($row !== null) {
            $position++;
        }

        return $row;
    }

    private function merge(array &$cursor): void
    {
        $kind = $cursor['kind'];
        if ($kind === 'exemptions' && array_key_exists('reuse', $cursor)) {
            $cursor['roots'][$kind] = $cursor['reuse'];
            $cursor['phase'] = 'done';

            return;
        }
        $count = $cursor['runs'][$kind];
        if ($count < 2) {
            $cursor['phase'] = 'tree';
            $cursor['position'] = 0;
            $cursor['levels'] = [];
            $cursor['leaf'] = [];
            $cursor['pending'] = null;

            return;
        }
        $base = $kind.'-'.$cursor['level'].'-';
        $dest = $kind.'-'.($cursor['level'] + 1).'-'.$cursor['pair'].'-';
        $first = 2 * $cursor['pair'];
        $cursor['positions'] ??= [0, 0];
        $buffers = $out = [];
        while (count($out) < AddressListIndex::FANOUT) {
            $cursor['left'] ??= $this->row($base.$first, $cursor['positions'][0], $buffers);
            $cursor['right'] ??= $first + 1 < $count ? $this->row($base.($first + 1), $cursor['positions'][1], $buffers) : null;
            if ($cursor['left'] === null && $cursor['right'] === null) {
                break;
            }
            $out[] = AddressListIndex::mergeHeads($cursor['left'], $cursor['right']);
        }
        $this->save($dest.$cursor['output']++, json_encode($out, JSON_THROW_ON_ERROR));
        if (count($out) < AddressListIndex::FANOUT) {
            unset($cursor['positions'],$cursor['left'],$cursor['right']);
            $cursor['output'] = 0;
            if (++$cursor['pair'] * 2 >= $count) {
                $cursor['pair'] = 0;
                $cursor['level']++;
                $cursor['runs'][$kind] = intdiv($count + 1, 2);
            }
        }
    }

    private function tree(array &$cursor): void
    {
        $kind = $cursor['kind'];
        $buffers = [];
        $directory = $this->directory.'-'.$kind;
        for ($i = 0; $i < AddressListIndex::FANOUT; $i++) {
            $row = $cursor['runs'][$kind] > 0 ? $this->row($kind.'-'.$cursor['level'].'-0', $cursor['position'], $buffers) : null;
            if ($row !== null && $kind !== 'hosts' && $cursor['pending'] !== null && $row[2] === $cursor['pending'][2]
                && AddressListIndex::step($cursor['pending'][1], 1) === $row[0]) {
                $cursor['pending'][1] = $row[1];

                continue;
            }
            if ($cursor['pending'] !== null) {
                $cursor['leaf'][] = bin2hex(AddressListIndex::record($kind, $cursor['pending']));
                if (count($cursor['leaf']) === AddressListIndex::FANOUT) {
                    $this->leaf($cursor, $directory);
                }
            }
            $cursor['pending'] = $row;
            if ($row === null) {
                $root = [];
                $bytes = hex2bin(implode('', $cursor['leaf']));
                if ($kind === 'farms' && $cursor['levels'] === [] && strlen($bytes) <= 4096 && $bytes !== '') {
                    $root = ['inline' => base64_encode($bytes), 'checksum' => hash('sha256', $bytes)];
                } else {
                    if ($cursor['leaf'] !== []) {
                        $this->leaf($cursor, $directory);
                    }
                    for ($level = 0; $level < count($cursor['levels']); $level++) {
                        $entries = $cursor['levels'][$level];
                        if ($entries === []) {
                            continue;
                        }
                        if ($level === count($cursor['levels']) - 1 && count($entries) === 1) {
                            $root = ['directory' => $directory, 'height' => $level, 'digest' => substr($entries[0], 32)];
                            break;
                        }
                        $this->branch($cursor, $directory, $level);
                    }
                }
                $cursor['roots'][$kind] = $root;
                $cursor['kind'] = match ($kind) {
                    'hosts' => 'farms','farms' => 'exemptions',default => 'done'
                };
                $cursor['phase'] = $cursor['kind'] === 'done' ? 'done' : 'merge';
                $cursor['level'] = $cursor['pair'] = $cursor['output'] = 0;

                return;
            }
        }
    }

    private function leaf(array &$cursor, string $directory): void
    {
        $digest = $this->index->writeNode($directory, hex2bin(implode('', $cursor['leaf'])));
        $cursor['levels'][0][] = substr($cursor['leaf'][0], 0, 32).$digest;
        $cursor['leaf'] = [];
        if (count($cursor['levels'][0]) === AddressListIndex::FANOUT) {
            $this->branch($cursor, $directory, 0);
        }
    }

    private function branch(array &$cursor, string $directory, int $level): void
    {
        $entries = $cursor['levels'][$level];
        $digest = $this->index->writeNode($directory, hex2bin(implode('', $entries)));
        $cursor['levels'][$level] = [];
        $cursor['levels'][$level + 1][] = substr($entries[0], 0, 32).$digest;
        if (count($cursor['levels'][$level + 1]) === AddressListIndex::FANOUT) {
            $this->branch($cursor, $directory, $level + 1);
        }
    }
}
