<?php

declare(strict_types=1);

namespace Botect\Contracts;

use Closure;

interface AddressListStore
{
    public function persistent(): bool;

    public function read(string $scope): array;

    /** Nonblocking atomic mutation of the small publication and refresh record. */
    public function update(string $scope, Closure $change): mixed;

    /** Artifacts are isolated by credential scope and a random build directory. */
    public function get(string $scope, string $directory, string $key): ?string;

    public function put(string $scope, string $directory, string $key, string $bytes): void;

    /** Extend a verified node's storage lifetime before extending its publication. */
    public function renew(string $scope, string $directory, string $digest, string $bytes): void;

    /** Delete at most one batch of retired artifacts. True means empty, false means keys were removed, null means stalled. */
    public function prune(string $scope, string $directory): ?bool;
}
