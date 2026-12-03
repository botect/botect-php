<?php

declare(strict_types=1);

use Botect\Contracts\AddressListStore;
use Botect\Contracts\TimeoutAwareTransport;
use Botect\Http\Response;
use Botect\Support\AddressListFormat;

final class AddressListFixtureTransport implements TimeoutAwareTransport
{
    public array $requests = [];

    public array $timeouts = [];

    public ?Closure $intercept = null;

    public array $manifest;

    public array $pages;

    public function __construct(array $records = [])
    {
        $this->publish($records);
    }

    public function publish(array $records): void
    {
        $counts = array_fill_keys(array_values(AddressListFormat::COUNTS), 0);
        $hash = hash_init('sha256');
        hash_update($hash, "botect-address-lists-v1\n");
        foreach ($records as $r) {
            hash_update($hash, json_encode($r, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
            $counts[AddressListFormat::COUNTS[$r[0]]]++;
        }
        $this->pages = array_chunk($records, 8192);
        $now = time();
        $this->manifest = ['schema_version' => 1, 'status' => 'ok', 'version' => hash_final($hash), 'generated_at' => $now, 'refresh_after' => $now + 300, 'expires_at' => $now + 1800, 'page_count' => count($this->pages), 'counts' => $counts];
    }

    public function withTimeouts(int $connectTimeoutMs, int $timeoutMs): static
    {
        $this->timeouts[] = [$connectTimeoutMs, $timeoutMs];

        return $this;
    }

    public function send(string $method, string $url, array $headers, ?string $body): Response
    {
        $this->requests[] = [$method, $url, $headers, $body];
        $m = $this->manifest;
        if (preg_match('~/pages/(\d+)$~', $url, $found)) {
            $page = (int) $found[1];
            $m = ['schema_version' => 1, 'version' => $m['version'], 'page' => $page, 'records' => $this->pages[$page]];
        } elseif (str_ends_with($url, '?known_version='.$m['version'])) {
            $m['status'] = 'unchanged';
        }

        return ($this->intercept === null ? null : ($this->intercept)($url, $m)) ?? new Response(200, json_encode($m, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}

final class ObservedAddressStore implements AddressListStore
{
    public array $reads = [];

    public int $states = 0;

    public int $updates = 0;

    public ?Closure $pruneHook = null;

    public ?Closure $writeHook = null;

    public function __construct(public AddressListStore $inner) {}

    public function persistent(): bool
    {
        return $this->inner->persistent();
    }

    public function read(string $scope): array
    {
        $this->states++;

        return $this->inner->read($scope);
    }

    public function update(string $scope, Closure $change): mixed
    {
        $this->updates++;

        return $this->inner->update($scope, $change);
    }

    public function get(string $scope, string $directory, string $key): ?string
    {
        if (preg_match('/-(hosts|farms|exemptions)$/D', $directory, $group)) {
            $this->reads[$group[1]] = ($this->reads[$group[1]] ?? 0) + 1;
        }

        return $this->inner->get($scope, $directory, $key);
    }

    public function put(string $scope, string $directory, string $key, string $bytes): void
    {
        $this->inner->put($scope, $directory, $key, $bytes);
        if ($this->writeHook) {
            ($this->writeHook)($directory, $key);
        }
    }

    public function renew(string $scope, string $directory, string $digest, string $bytes): void
    {
        $this->inner->renew($scope, $directory, $digest, $bytes);
    }

    public function prune(string $scope, string $directory): ?bool
    {
        if ($this->pruneHook) {
            ($this->pruneHook)();
        }

        return $this->inner->prune($scope, $directory);
    }
}
