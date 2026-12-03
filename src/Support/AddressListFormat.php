<?php

declare(strict_types=1);

namespace Botect\Support;

use stdClass;
use UnexpectedValueException;

final class AddressListFormat
{
    public const PREFIX = "botect-address-lists-v1\n";

    public const PAGE_SIZE = 8192;

    public const COUNTS = [
        'block_address' => 'block_addresses', 'challenge_address' => 'challenge_addresses',
        'farm_range' => 'farm_ranges', 'crawler_cidr' => 'crawler_cidrs', 'trusted_range' => 'trusted_ranges',
    ];

    public static function require(bool $condition): void
    {
        if (! $condition) {
            throw new UnexpectedValueException('Invalid address-list evidence.');
        }
    }

    public static function manifest(stdClass $data): array
    {
        $manifest = (array) $data;
        self::require(($manifest['schema_version'] ?? null) === 1 && in_array($manifest['status'] ?? null, ['ok', 'unchanged', 'disabled'], true)
            && isset($manifest['counts']) && $manifest['counts'] instanceof stdClass && array_key_exists('version', $manifest));
        foreach (['generated_at', 'expires_at', 'refresh_after', 'page_count'] as $key) {
            self::require(is_int($manifest[$key] ?? null) && $manifest[$key] >= 0);
        }
        $disabled = $manifest['status'] === 'disabled';
        self::require($disabled ? $manifest['version'] === null : is_string($manifest['version']) && preg_match('/^[a-f0-9]{64}$/D', $manifest['version']) === 1);
        self::require($manifest['generated_at'] <= time() + 30 && $manifest['refresh_after'] === $manifest['generated_at'] + 300
            && $manifest['expires_at'] === $manifest['generated_at'] + ($disabled ? 0 : 1800));
        $counts = [];
        foreach (self::COUNTS as $name) {
            $count = $manifest['counts']->$name ?? null;
            self::require(is_int($count) && $count >= 0);
            $counts[$name] = $count;
        }
        $total = array_sum($counts);
        self::require($manifest['page_count'] === (int) ceil($total / self::PAGE_SIZE) && (! $disabled || $total === 0));

        return ['schema_version' => 1, 'version' => $manifest['version'], 'status' => $manifest['status'], 'generated_at' => $manifest['generated_at'],
            'refresh_after' => $manifest['refresh_after'], 'expires_at' => $manifest['expires_at'], 'page_count' => $manifest['page_count'], 'counts' => $counts];
    }

    public static function page(stdClass $data, array $manifest, int $page): array
    {
        $remaining = array_sum($manifest['counts']) - $page * self::PAGE_SIZE;
        self::require(($data->schema_version ?? null) === 1 && ($data->version ?? null) === $manifest['version']
            && ($data->page ?? null) === $page && is_array($data->records ?? null)
            && $remaining > 0 && count($data->records) === min(self::PAGE_SIZE, $remaining));

        return $data->records;
    }

    public static function line(array $record): string
    {
        return json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
    }

    /** Convert only for lookup. Ordering and hashing use the original tuple. */
    public static function interval(mixed $record): array
    {
        self::require(is_array($record) && array_is_list($record) && is_string($record[0] ?? null) && isset(self::COUNTS[$record[0]]) && is_string($record[1] ?? null));
        if ($record[0] === 'trusted_range') {
            self::require(count($record) === 4 && is_string($record[2]) && preg_match('/^[a-f0-9]{32}$/D', $record[1]) === 1
                && preg_match('/^[a-f0-9]{32}$/D', $record[2]) === 1 && strcmp($record[1], $record[2]) <= 0
                && ($record[3] === null || is_int($record[3]) && $record[3] > 0));

            return [$record[1], $record[2], $record[3] ?? PHP_INT_MAX, 0];
        }
        $crawler = $record[0] === 'crawler_cidr';
        self::require(count($record) === ($crawler ? 2 : 3) && ($crawler || is_int($record[2]) && $record[2] > 0));
        if ($crawler || $record[0] === 'farm_range') {
            $cidr = $record[1];
            self::require($crawler || str_contains($cidr, '/'));
            if (str_contains($cidr, '/')) {
                [$address,$prefix] = explode('/', $cidr, 2);
                self::require(preg_match('/^[0-9]+$/D', $prefix) === 1);
                $cidr = $address.'/'.(ltrim($prefix, '0') ?: '0');
            }
            [$start,$end] = IpRangeSet::cidr($cidr);

            return [bin2hex($start), bin2hex($end), $crawler ? PHP_INT_MAX : $record[2], 0];
        }
        $bytes = IpRangeSet::address($record[1]);
        $canonical = str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff") ? inet_ntop(substr($bytes, 12)) : inet_ntop($bytes);
        self::require($canonical === $record[1] && $record[2] <= 0xFFFFFFFF);
        $hex = bin2hex($bytes);

        return [$hex, $hex, $record[0] === 'block_address' ? $record[2] : 0, $record[0] === 'challenge_address' ? $record[2] : 0];
    }

    public static function follows(array $record, ?array $previous): bool
    {
        if ($previous === null) {
            return true;
        }
        $tags = array_keys(self::COUNTS);
        $type = array_search($record[0], $tags, true) <=> array_search($previous[0], $tags, true);
        $order = $type ?: strcmp($record[1], $previous[1]);
        if ($order !== 0) {
            return $order > 0;
        }

        return match ($record[0]) {
            'trusted_range' => (strcmp($record[2], $previous[2]) ?: (($record[3] ?? -1) <=> ($previous[3] ?? -1))) > 0,
            'farm_range' => $record[2] > $previous[2],
            default => false,
        };
    }

    public static function group(string $tag): string
    {
        return match ($tag) {
            'block_address','challenge_address' => 'hosts',
            'farm_range' => 'farms',
            default => 'exemptions',
        };
    }
}
