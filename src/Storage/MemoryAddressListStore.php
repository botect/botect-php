<?php

declare(strict_types=1);

namespace Botect\Storage;

use Botect\Contracts\AddressListStore;
use Closure;

final class MemoryAddressListStore implements AddressListStore
{
    private array $states = [];

    private array $artifacts = [];

    public function persistent(): bool
    {
        return false;
    }

    public function read(string $scope): array
    {
        return $this->states[$scope] ?? [];
    }

    public function update(string $scope, Closure $change): mixed
    {
        $state = $this->read($scope);
        $result = $change($state);
        $this->states[$scope] = $state;

        return $result;
    }

    public function get(string $scope, string $directory, string $key): ?string
    {
        return $this->artifacts[$scope][$directory][$key] ?? null;
    }

    public function put(string $scope, string $directory, string $key, string $bytes): void
    {
        $this->artifacts[$scope][$directory][$key] = $bytes;
    }

    public function renew(string $scope, string $directory, string $digest, string $bytes): void
    {
        // In-memory artifacts have no TTL.
    }

    public function prune(string $scope, string $directory): bool
    {
        for ($i = 0; $i < 128 && ! empty($this->artifacts[$scope][$directory]); $i++) {
            array_pop($this->artifacts[$scope][$directory]);
        }
        if (! empty($this->artifacts[$scope][$directory])) {
            return false;
        }
        unset($this->artifacts[$scope][$directory]);

        return true;
    }
}
