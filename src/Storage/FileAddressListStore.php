<?php

declare(strict_types=1);

namespace Botect\Storage;

use Botect\Contracts\AddressListStore;
use Closure;
use FilesystemIterator;
use RuntimeException;

final readonly class FileAddressListStore implements AddressListStore
{
    public function __construct(private string $directory) {}

    public function persistent(): bool
    {
        return true;
    }

    private function path(string ...$parts): string
    {
        foreach ($parts as $part) {
            if (! preg_match('/^[a-z0-9_-]{1,100}$/D', $part)) {
                throw new RuntimeException('Invalid address-list artifact key.');
            }
        }

        return $this->directory.'/'.implode('/', $parts);
    }

    public function read(string $scope): array
    {
        $path = $this->path($scope).'/state.json';

        if (! is_file($path)) {
            return [];
        }
        $bytes = file_get_contents($path, length: 1048577);
        if ($bytes === false) {
            throw new RuntimeException('Cannot read address-list state.');
        }
        // A torn or damaged pointer is a cold start. The next writer can repair it.
        $state = strlen($bytes) <= 1048576 ? json_decode($bytes, true, 32) : null;

        return is_array($state) ? $state : [];
    }

    public function update(string $scope, Closure $change): mixed
    {
        $directory = $this->path($scope);
        Files::directory($directory);
        $lock = fopen($directory.'/state.lock', 'c');
        if (! $lock) {
            throw new RuntimeException('Cannot open address-list lock.');
        }
        try {
            chmod($directory.'/state.lock', 0600);
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Address-list state is busy.');
            }
            $state = $previous = $this->read($scope);
            $result = $change($state);
            if ($state !== $previous) {
                Files::write($directory.'/state.json', $state);
            }

            return $result;
        } finally {
            fclose($lock);
        }
    }

    public function get(string $scope, string $directory, string $key): ?string
    {
        $path = $this->path($scope, $directory, $key);
        if (! is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path, length: 1048608);

        return $bytes === false ? null : $bytes;
    }

    public function put(string $scope, string $directory, string $key, string $bytes): void
    {
        $path = $this->path($scope, $directory, $key);
        Files::directory(dirname($path));
        $tmp = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        try {
            if (file_put_contents($tmp, $bytes) !== strlen($bytes) || ! chmod($tmp, 0600) || ! rename($tmp, $path)) {
                throw new RuntimeException('Cannot write address-list artifact.');
            }
        } finally {
            if (file_exists($tmp)) {
                unlink($tmp);
            }
        }
    }

    public function renew(string $scope, string $directory, string $digest, string $bytes): void
    {
        // Immutable files live until their generation is pruned.
    }

    /** Called under the scope lock. All but a fixed number of build directories are reclaimable. */
    public function reconcile(string $scope, array $state): ?bool
    {
        $protected = array_column($state['active']['roots'] ?? [], 'directory');
        $stage = $state['stage']['directory'];
        foreach (['', '-hosts', '-farms', '-exemptions'] as $suffix) {
            $protected[] = $stage.$suffix;
        }
        foreach (new FilesystemIterator($this->path($scope)) as $entry) {
            $name = $entry->getFilename();
            if (preg_match('/^[a-f0-9]{32}(?:-(?:hosts|farms|exemptions))?$/D', $name)
                && ! in_array($name, $protected, true) && ! $entry->isLink() && $entry->isDir()) {
                return $this->prune($scope, $name) === null ? null : false;
            }
        }

        return true;
    }

    public function prune(string $scope, string $directory): ?bool
    {
        $path = $this->path($scope, $directory);
        if (! is_dir($path)) {
            return true;
        }
        $removed = 0;
        foreach (new FilesystemIterator($path) as $file) {
            if ($removed === 32) {
                return false;
            }
            if (! unlink($file->getPathname())) {
                return $removed > 0 ? false : null;
            }
            $removed++;
        }

        if (rmdir($path)) {
            return true;
        }

        return $removed > 0 ? false : null;
    }
}
