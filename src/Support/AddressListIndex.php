<?php

declare(strict_types=1);

namespace Botect\Support;

use Botect\Contracts\AddressListStore;
use UnexpectedValueException;

/** A root names the immutable directory, digest and tree height. */
final readonly class AddressListIndex
{
    public const FANOUT = 128;

    public function __construct(private AddressListStore $store, private string $scope) {}

    public static function step(string $hex, int $delta): ?string
    {
        $packed = hex2bin($hex);
        for ($i = 15; $i >= 0; $i--) {
            $n = ord($packed[$i]) + $delta;
            $packed[$i] = chr($n & 255);
            if ($n >= 0 && $n <= 255) {
                return bin2hex($packed);
            }
        }

        return null;
    }

    /** Consume one segment of two sorted, internally disjoint interval streams. */
    public static function mergeHeads(?array &$left, ?array &$right): array
    {
        if ($right === null || ($left !== null && strcmp($left[1], $right[0]) < 0)) {
            $out = $left;
            $left = null;

            return $out;
        }
        if ($left === null || strcmp($right[1], $left[0]) < 0) {
            $out = $right;
            $right = null;

            return $out;
        }
        $order = strcmp($left[0], $right[0]);
        if ($order !== 0) {
            if ($order < 0) {
                $earlier = &$left;
                $boundary = $right[0];
            } else {
                $earlier = &$right;
                $boundary = $left[0];
            }
            $out = $earlier;
            $out[1] = self::step($boundary, -1);
            $earlier[0] = $boundary;

            return $out;
        }
        $end = strcmp($left[1], $right[1]) <= 0 ? $left[1] : $right[1];
        $out = [$left[0], $end, max($left[2], $right[2]), max($left[3], $right[3])];
        foreach ([&$left, &$right] as &$head) {
            if ($head[1] === $end) {
                $head = null;
            } else {
                $head[0] = self::step($end, 1);
            }
        }

        return $out;
    }

    /** Compile a bounded input batch into a sorted run using pairwise merges. */
    public static function run(array $rows): array
    {
        if (count($rows) < 2) {
            return $rows;
        }
        $middle = intdiv(count($rows), 2);
        $a = self::run(array_slice($rows, 0, $middle));
        $packed = self::run(array_slice($rows, $middle));
        $out = [];
        $i = $j = 0;
        $left = $right = null;
        while (true) {
            $left ??= $a[$i++] ?? null;
            $right ??= $packed[$j++] ?? null;
            if ($left === null && $right === null) {
                return $out;
            }
            $out[] = self::mergeHeads($left, $right);
        }
    }

    public static function record(string $kind, array $row): string
    {
        return $kind === 'hosts' ? hex2bin($row[0]).pack('NN', $row[2], $row[3])
            : hex2bin($row[0].$row[1]).pack('J', $row[2]);
    }

    public function writeNode(string $directory, string $bytes): string
    {
        AddressListFormat::require(strlen($bytes) > 0 && strlen($bytes) < 16384);
        $digest = hash('sha256', $bytes);
        $this->store->put($this->scope, $directory, $digest, $bytes);

        return $digest;
    }

    public function node(string $directory, string $digest): string
    {
        $bytes = $this->store->get($this->scope, $directory, $digest);
        if ($bytes === null || ! hash_equals($digest, hash('sha256', $bytes))) {
            throw new UnexpectedValueException('Missing or damaged address-list node.');
        }

        return $bytes;
    }

    /** Retain verified ancestors within this batch. Only digest and child cursors cross checkpoints. */
    public function verify(array $root, array &$path, int $deadline): bool
    {
        if (isset($root['inline'])) {
            $bytes = base64_decode($root['inline'], true);
            AddressListFormat::require(is_string($bytes) && hash_equals($root['checksum'], hash('sha256', $bytes)));
        }
        if (! isset($root['digest'])) {
            return true;
        }
        if ($path === []) {
            $path[] = [$root['digest'], 0, $root['height']];
        }
        $parents = [];
        for ($step = 0; $step < 256 && $path !== [] && hrtime(true) < $deadline; $step++) {
            $i = array_key_last($path);
            [$digest, $child, $height] = $path[$i];
            $bytes = $parents[$digest] ?? $this->node($root['directory'], $digest);
            if ($child === 0) {
                if (hrtime(true) >= $deadline) {
                    break;
                }
                $this->store->renew($this->scope, $root['directory'], $digest, $bytes);
            }
            if ($height > 0 && $child * 48 < strlen($bytes)) {
                $parents[$digest] = $bytes;
                $path[$i][1]++;
                $path[] = [bin2hex(substr($bytes, $child * 48 + 16, 32)), 0, $height - 1];
            } else {
                unset($parents[$digest]);
                array_pop($path);
            }
        }

        return $path === [];
    }

    public function lookup(array $root, string $kind, string $ip, int $now): ?string
    {
        if ($root === []) {
            return null;
        }
        $height = $root['height'] ?? 0;
        $digest = $root['digest'] ?? null;
        while (true) {
            $bytes = isset($root['inline']) ? base64_decode($root['inline'], true) : $this->node($root['directory'], $digest);
            if (isset($root['inline'])) {
                AddressListFormat::require(is_string($bytes) && hash_equals($root['checksum'], hash('sha256', $bytes)));
            }
            $width = $height > 0 ? 48 : ($kind === 'hosts' ? 24 : 40);
            $lo = 0;
            $hi = intdiv(strlen($bytes), $width);
            while ($lo < $hi) {
                $mid = intdiv($lo + $hi, 2);
                if (strcmp(substr($bytes, $mid * $width, 16), $ip) <= 0) {
                    $lo = $mid + 1;
                } else {
                    $hi = $mid;
                }
            }
            if ($lo === 0) {
                return null;
            }
            $record = substr($bytes, ($lo - 1) * $width, $width);
            if ($height-- > 0) {
                $digest = bin2hex(substr($record, 16));

                continue;
            }
            if ($kind === 'hosts') {
                if (substr($record, 0, 16) !== $ip) {
                    return null;
                }
                $ends = unpack('Nblock/Nchallenge', substr($record, 16));

                return $ends['block'] > $now ? 'block_address' : ($ends['challenge'] > $now ? 'challenge_address' : null);
            }

            return strcmp($ip, substr($record, 16, 16)) <= 0 && unpack('J', substr($record, 32))[1] > $now
                ? ($kind === 'farms' ? 'farm_range' : 'exempt') : null;
        }
    }
}
