<?php

declare(strict_types=1);

namespace Botect\Laravel;

use Botect\Contracts\AddressListStore;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use RuntimeException;
use UnexpectedValueException;

/**
 * Laravel has no portable conditional replace. A pause after the final revision check
 * can still replace newer state. Stale matches end at record or manifest expiry (at
 * most 30 minutes from generation). The next successful refresh corrects the state.
 */
final class LaravelAddressListStore implements AddressListStore
{
    private const TTL = 7200;

    // Inventory outlives its artifacts even when metadata renewal is coalesced.
    private const INVENTORY_TTL = 10800;

    private ?string $lastReadKey = null;

    private int $lastReadPage = 0;

    private array $renewedInventory = [];

    public function __construct(private readonly Repository $cache) {}

    public function persistent(): bool
    {
        return true;
    }

    /**
     * Laravel's MySQL cache table allows 191 characters for a key, with the
     * application's own prefix included. Hashing the scope and directory keeps
     * the longest name here at 121.
     */
    private function prefix(string $scope, ?string $directory = null): string
    {
        return 'botect:lists:v2:'.substr(hash('sha256', $directory === null ? $scope : $scope.':'.$directory), 0, 40);
    }

    public function read(string $scope): array
    {
        $state = $this->cache->get($this->prefix($scope));

        if (! is_array($state)) {
            return [];
        }
        if (array_key_exists('revision', $state)) {
            $state['revision'] = self::counter($state['revision']) ?? throw new UnexpectedValueException('Invalid address-list revision.');
        }

        return $state;
    }

    /** Redis returns standalone numeric cache values as strings. Require a lossless integer round trip. */
    private static function counter(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (! is_string($value)) {
            return null;
        }
        $number = (int) $value;

        return $number >= 0 && (string) $number === $value ? $number : null;
    }

    private function locked(string $key, Closure $work): mixed
    {
        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new RuntimeException('Address-list publication requires atomic locks.');
        }
        $lock = $store->lock($key.':lock', 30);
        if (! $lock->get()) {
            throw new RuntimeException('Address-list state is busy.');
        }
        try {
            return $work($lock);
        } finally {
            $lock->release();
        }
    }

    public function update(string $scope, Closure $change): mixed
    {
        $key = $this->prefix($scope);

        return $this->locked($key, function ($lock) use ($scope, $key, $change) {
            $state = $previous = $this->read($scope);
            $revision = $previous['revision'] ?? 0;
            $result = $change($state);
            // The revision belongs to the adapter, including when the caller restores a checkpoint.
            if (array_key_exists('revision', $previous)) {
                $state['revision'] = $revision;
            } else {
                unset($state['revision']);
            }
            if ($state === $previous) {
                return $result;
            }
            if ($revision === PHP_INT_MAX) {
                throw new UnexpectedValueException('Address-list revision overflow.');
            }
            $state['revision'] = $revision + 1;
            if ((is_callable([$lock, 'isOwnedByCurrentProcess']) && ! $lock->isOwnedByCurrentProcess())
                || ($this->read($scope)['revision'] ?? 0) !== $revision) {
                throw new RuntimeException('Address-list state write failed.');
            }

            $this->write($key, $state, self::TTL);

            return $result;
        });
    }

    private function write(string $key, mixed $value, int $ttl): void
    {
        if ($this->cache->put($key, $value, $ttl)) {
            return;
        }
        // MySQL can report zero changed rows for an identical value and expiry.
        $stored = $this->cache->get($key);
        if (is_int($value)) {
            $stored = self::counter($stored);
        }
        if ($stored !== $value) {
            throw new RuntimeException('Address-list cache write failed.');
        }
    }

    public function get(string $scope, string $directory, string $key): ?string
    {
        $key = $this->prefix($scope, $directory).':'.$key;
        $value = $this->cache->get($key);
        if (! is_string($value) || ! preg_match('/^(0|[1-9][0-9]*):/', $value, $match)) {
            return null;
        }
        $page = self::counter($match[1]);
        if ($page === null) {
            return null;
        }
        $encoded = substr($value, strlen($match[0]));
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || base64_encode($bytes) !== $encoded) {
            return null;
        }
        $this->lastReadKey = $key;
        $this->lastReadPage = $page;

        return $bytes;
    }

    public function put(string $scope, string $directory, string $key, string $bytes): void
    {
        $dir = $this->prefix($scope, $directory);
        $this->locked($dir, function () use ($dir, $key, $bytes) {
            $head = $dir.':inventory';
            $stored = $this->cache->get($head);
            $lastPage = $stored === null ? null : (self::counter($stored) ?? throw new UnexpectedValueException('Invalid address-list inventory head.'));
            $page = $lastPage ?? 0;
            $keys = $this->cache->get($head.'-'.$page, []);
            if (! is_array($keys)) {
                throw new UnexpectedValueException('Invalid address-list inventory page.');
            }
            if (! isset($keys[$key]) && count($keys) >= 64) {
                if ($page === PHP_INT_MAX) {
                    throw new UnexpectedValueException('Address-list inventory overflow.');
                }
                $page++;
                $keys = [];
            }
            // Register before writing, so a crash cannot leave a live unindexed artifact.
            if ($page !== $lastPage) {
                $this->write($head, $page, self::INVENTORY_TTL);
            }
            if (! isset($keys[$key])) {
                $keys[$key] = true;
                $this->write($head.'-'.$page, $keys, self::INVENTORY_TTL);
            }
            $this->write($dir.':'.$key, $page.':'.base64_encode($bytes), self::TTL);
        });
    }

    private function touch(string $key, int $ttl): bool
    {
        return method_exists($this->cache, 'touch') && method_exists($this->cache->getStore(), 'touch') && $this->cache->touch($key, $ttl);
    }

    public function renew(string $scope, string $directory, string $digest, string $bytes): void
    {
        $dir = $this->prefix($scope, $directory);
        $key = $dir.':'.$digest;
        if ($this->lastReadKey !== $key && $this->get($scope, $directory, $digest) !== $bytes) {
            throw new RuntimeException('Missing address-list artifact during renewal.');
        }
        $page = $this->lastReadPage;
        $head = $dir.':inventory';
        foreach ([$head, $head.'-'.$page] as $metadata) {
            if (($this->renewedInventory[$metadata] ?? 0) > time()) {
                continue;
            }
            if (! $this->touch($metadata, self::INVENTORY_TTL)) {
                $value = $this->cache->get($metadata);
                if ($metadata === $head) {
                    $value = self::counter($value);
                }
                if ($value === null || ($metadata !== $head && ! is_array($value))) {
                    throw new UnexpectedValueException('Missing address-list artifact inventory.');
                }
                $this->write($metadata, $value, self::INVENTORY_TTL);
            }
            if (count($this->renewedInventory) >= 256) {
                $this->renewedInventory = [];
            }
            $this->renewedInventory[$metadata] = time() + 300;
        }
        if (! $this->touch($key, self::TTL)) {
            if (! hash_equals($digest, hash('sha256', $bytes))) {
                throw new UnexpectedValueException('Damaged address-list artifact during renewal.');
            }
            $this->write($key, $page.':'.base64_encode($bytes), self::TTL);
            if ($this->get($scope, $directory, $digest) !== $bytes) {
                throw new UnexpectedValueException('Address-list artifact renewal failed verification.');
            }
        }
    }

    public function prune(string $scope, string $directory): ?bool
    {
        $dir = $this->prefix($scope, $directory);

        return $this->locked($dir, function () use ($dir) {
            $head = $dir.':inventory';
            $page = $this->cache->get($head);
            if ($page === null) {
                return true;
            }
            $page = self::counter($page);
            if ($page === null) {
                // A damaged head cannot enumerate retired artifacts. Their TTL provides cleanup.
                $this->remove($head);

                return true;
            }
            $chunk = $head.'-'.$page;
            $keys = $this->cache->get($chunk);
            $removed = false;
            if (is_array($keys)) {
                foreach (array_keys($keys) as $key) {
                    $removed = $this->remove($dir.':'.$key) || $removed;
                }
            }
            if ($keys !== null) {
                $removed = $this->remove($chunk) || $removed;
            }
            if ($page === 0) {
                $this->remove($head);

                return true;
            }
            $this->write($head, $page - 1, self::INVENTORY_TTL);

            return $removed ? false : null;
        });
    }

    private function remove(string $key): bool
    {
        $removed = $this->cache->forget($key);
        if (! $removed && $this->cache->has($key)) {
            throw new RuntimeException('Address-list artifact deletion failed.');
        }

        return $removed;
    }
}
