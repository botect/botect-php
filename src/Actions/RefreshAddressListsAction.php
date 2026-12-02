<?php

declare(strict_types=1);

namespace Botect\Actions;

use Botect\ApiClient;
use Botect\Configuration;
use Botect\Contracts\AddressListStore;
use Botect\Contracts\Dispatcher;
use Botect\Delivery;
use Botect\Exceptions\DeliveryException;
use Botect\Operation;
use Botect\Storage\FileAddressListStore;
use Botect\Support\AddressListCompiler;
use Botect\Support\AddressListFormat;
use Botect\Support\AddressListIndex;
use Throwable;

final readonly class RefreshAddressListsAction
{
    private string $scope;

    public function __construct(private Configuration $config, private AddressListStore $store)
    {
        $this->scope = $config->enforcementScope();
    }

    private function delivery(bool $lazy): ?Delivery
    {
        if (! $this->config->addressListsEnabled || ($lazy && ! $this->store->persistent())) {
            return null;
        }
        $owner = bin2hex(random_bytes(16));
        $claimed = $this->store->update($this->scope, static function (array &$stored) use ($owner, $lazy) {
            if (($stored['lease'] ?? 0) > time() || ($stored['backoff'] ?? 0) > time() || ($lazy && ! self::due($stored))) {
                return false;
            }
            $stored['owner'] = $owner;
            $stored['lease'] = time() + 30;
            $stored['execution'] = null;

            return true;
        });

        return $claimed ? Delivery::make(Operation::RefreshAddressLists, 'sdk_address_list', ['scope' => $this->scope, 'owner' => $owner], $this->scope.'|'.$owner) : null;
    }

    public static function due(array $stored): bool
    {
        return ($stored['lease'] ?? 0) <= time() && ($stored['backoff'] ?? 0) <= time() && (! empty($stored['finishing']) || isset($stored['stage']) || ! empty($stored['retired']) || ($stored['refresh'] ?? 0) <= time());
    }

    public function dispatch(Dispatcher $dispatcher, bool $lazy = false): bool
    {
        $delivery = null;
        try {
            $delivery = $this->delivery($lazy);
            if ($delivery === null) {
                return false;
            }
            if ($dispatcher->dispatch($delivery)) {
                return true;
            }
        } catch (Throwable) {
        }
        if ($delivery !== null) {
            $this->store->update($this->scope, static function (array &$stored) use ($delivery) {
                if (($stored['owner'] ?? null) === $delivery->payload['owner'] && empty($stored['execution'])) {
                    $stored['lease'] = 0;
                    $stored['backoff'] = time() + 5;
                    unset($stored['owner']);
                }
            });
        }

        return false;
    }

    public function blocking(ApiClient $client): bool
    {
        do {
            $delivery = $this->delivery(false);
            if ($delivery === null) {
                return false;
            }
            $done = $this->execute($delivery, $client);
        } while ($done === null);

        return $done && ($this->store->read($this->scope)['active']['manifest']['expires_at'] ?? 0) > time();
    }

    private static function discard(array &$stored): void
    {
        if (isset($stored['stage'])) {
            $dir = $stored['stage']['directory'];
            foreach ([$dir, $dir.'-hosts', $dir.'-farms', $dir.'-exemptions'] as $directory) {
                $stored['retired'][$directory] = true;
            }
        }
        unset($stored['stage']);
    }

    private static function retireActive(array &$stored): void
    {
        foreach ($stored['active']['roots'] ?? [] as $root) {
            if (isset($root['directory'])) {
                $stored['retired'][$root['directory']] = true;
            }
        }
        unset($stored['active']);
    }

    public function repair(array $active): void
    {
        $this->store->update($this->scope, static function (array &$stored) use ($active) {
            if (($stored['active'] ?? null) !== $active) {
                return;
            }
            self::retireActive($stored);
            self::discard($stored);
            unset($stored['owner'], $stored['execution'], $stored['gone'], $stored['finishing']);
            $stored['backoff'] = $stored['lease'] = $stored['refresh'] = 0;
        });
    }

    /** Null means successfully checkpointed work remains due. */
    public function execute(Delivery $delivery, ApiClient $client, ?int $deadline = null): ?bool
    {
        $deferred = $deadline !== null;
        $deadline ??= hrtime(true) + 8000000000;
        $owner = $delivery->payload['owner'] ?? null;
        if (! $this->config->addressListsEnabled || ($delivery->payload['scope'] ?? null) !== $this->scope || ! is_string($owner)) {
            return false;
        }
        $workDeadline = $deadline - 100000000;
        if ($deferred && hrtime(true) >= $workDeadline) {
            $this->store->update($this->scope, static function (array &$stored) use ($owner) {
                if (($stored['owner'] ?? null) === $owner && empty($stored['execution'])) {
                    unset($stored['owner']);
                    $stored['lease'] = 0;
                }
            });

            return null;
        }
        $execution = bin2hex(random_bytes(16));
        $state = $this->store->update($this->scope, static function (array &$stored) use ($owner, $execution) {
            if (($stored['owner'] ?? null) !== $owner || (! empty($stored['execution']) && $stored['lease'] > time())) {
                return null;
            }
            if (($stored['backoff'] ?? 0) > time()) {
                throw new DeliveryException(true, retryAfterSeconds: $stored['backoff'] - time());
            }
            $stored['execution'] = $execution;
            $stored['lease'] = time() + 30;

            return $stored;
        });
        if ($state === null) {
            return false;
        }
        $checkpoint = function (bool $release = false) use (&$state, $owner, $execution): bool {
            return $this->store->update($this->scope, static function (array &$stored) use (&$state, $owner, $execution, $release) {
                if (($stored['owner'] ?? null) !== $owner || ($stored['execution'] ?? null) !== $execution || $stored['lease'] <= time()) {
                    return false;
                }
                $state['lease'] = $release ? 0 : time() + 30;
                if ($release) {
                    unset($state['execution']);
                }
                $stored = $state;

                return true;
            });
        };
        $called = false;
        $stalled = false;
        $complete = $state['finishing'] ?? false;
        $failed = null;
        try {
            while (($remaining = (int) (($deadline - hrtime(true)) / 1000000) - 100) > 0) {
                if (! empty($state['retired'])) {
                    if (! $this->pruneRetired($state, $owner, $execution)) {
                        $stalled = true;
                        break;
                    }
                } elseif ($complete) {
                    break;
                } else {
                    if (! isset($state['stage'])) {
                        $state['stage'] = ['directory' => bin2hex(random_bytes(16)), 'phase' => $this->store instanceof FileAddressListStore ? 'reconcile' : 'manifest'];
                        if (! $checkpoint()) {
                            return false;
                        }

                        continue;
                    }
                    if ($state['stage']['phase'] === 'reconcile') {
                        $reconciled = $this->prune($owner, $execution, null);
                        if ($reconciled === null) {
                            $stalled = true;
                            break;
                        }
                        if ($reconciled) {
                            $state['stage']['phase'] = 'manifest';
                        }
                        if (! $checkpoint()) {
                            return false;
                        }

                        continue;
                    }
                    $stage = $state['stage'];
                    $compiler = new AddressListCompiler($this->store, $this->scope, $stage['directory']);
                    if (in_array($stage['phase'], ['manifest', 'pages'], true)) {
                        if ($called && ! $client->addressTimeoutAware()) {
                            break;
                        }
                        $called = true;
                        $total = min($remaining, $deferred ? $this->config->timeoutMs : $this->config->deliveryTimeoutMs);
                        $connect = min($total, $deferred ? $this->config->connectTimeoutMs : $this->config->deliveryConnectTimeoutMs);
                        $complete = $this->download($client, $compiler, $stage, $state, $connect, $total);
                    } elseif ($stage['phase'] === 'compile') {
                        $this->compile($compiler, $stage, $state['active'] ?? null, $execution, $workDeadline);
                    } else {
                        $complete = $this->verify($stage, $state, $workDeadline);
                    }
                    if ($complete) {
                        $state['finishing'] = true;
                    }
                    if (isset($state['stage'])) {
                        $state['stage'] = $stage;
                    }
                }
                if (! $checkpoint()) {
                    return false;
                }
            }
        } catch (Throwable $e) {
            $failed = $e instanceof DeliveryException ? $e : new DeliveryException(false, previous: $e);
            if (! $failed->retryable) {
                self::discard($state);
                self::retireActive($state);
                $state['refresh'] = 0;
            }
            $state['backoff'] = time() + 30;
            // Make the discard visible before removing any artifact. Keep unfinished cleanup due.
            while (! empty($state['retired']) && hrtime(true) < $workDeadline) {
                if (! $checkpoint()) {
                    return false;
                }
                try {
                    if (! $this->pruneRetired($state, $owner, $execution)) {
                        break;
                    }
                } catch (Throwable) {
                    break;
                }
            }
        }
        if (empty($state['retired']) || $failed !== null) {
            unset($state['finishing']);
        }
        if ($failed === null || ! $failed->retryable) {
            unset($state['owner']);
        }
        if (! $checkpoint(true)) {
            return false;
        }
        if ($failed !== null) {
            throw new DeliveryException($failed->retryable, $failed->status, $failed, retryAfterSeconds: 30);
        }

        if ($stalled) {
            return false;
        }

        return $complete && empty($state['retired']) ? isset($state['active']) : null;
    }

    private function pruneRetired(array &$state, string $owner, string $execution): bool
    {
        $directory = array_key_first($state['retired']);
        $result = $this->prune($owner, $execution, $directory);
        if ($result === true) {
            unset($state['retired'][$directory]);
        }

        return $result !== null;
    }

    private function prune(string $owner, string $execution, ?string $directory): ?bool
    {
        return $this->store->update($this->scope, function (array &$stored) use ($owner, $execution, $directory) {
            if (($stored['owner'] ?? null) !== $owner || ($stored['execution'] ?? null) !== $execution || $stored['lease'] <= time()) {
                return null;
            }
            if ($directory === null && $this->store instanceof FileAddressListStore) {
                return $this->store->reconcile($this->scope, $stored);
            }

            return isset($stored['retired'][$directory]) ? $this->store->prune($this->scope, $directory) : null;
        });
    }

    private function download(ApiClient $client, AddressListCompiler $compiler, array &$stage, array &$state, int $connect, int $total): bool
    {
        $page = $stage['phase'] === 'pages' ? $stage['page'] : null;
        $version = $page === null ? ($state['active']['manifest']['version'] ?? null) : $stage['manifest']['version'];
        try {
            $data = $client->addressListRead($version, $page, $connect, $total);
        } catch (DeliveryException $e) {
            if ($page === null || $e->status !== 410) {
                throw $e;
            }
            self::discard($state);
            if (($state['gone'] ?? null) === [$version, $page]) {
                throw new DeliveryException(true, 410);
            }
            $state['gone'] = [$version, $page];

            return false;
        }
        if ($page === null || ($data->status ?? null) === 'disabled') {
            $manifest = AddressListFormat::manifest($data);
            if ($manifest['status'] === 'disabled') {
                self::discard($state);
                self::retireActive($state);
                $state['refresh'] = $manifest['refresh_after'];
                unset($state['gone']);

                return true;
            } else {
                AddressListFormat::require($manifest['expires_at'] > time());
                $stage['manifest'] = $manifest;
                if ($manifest['status'] === 'unchanged') {
                    $active = $state['active'] ?? [];
                    AddressListFormat::require($version !== null && $version === $manifest['version'] && $active['manifest']['counts'] === $manifest['counts']);
                    $stage['roots'] = $active['roots'];
                    $stage['exemptionDigest'] = $active['exemptionDigest'];
                    $stage['phase'] = 'verify';
                } else {
                    $stage['page'] = 0;
                    $stage['phase'] = $manifest['page_count'] > 0 ? 'pages' : 'compile';
                }
            }
        } else {
            $records = AddressListFormat::page($data, $stage['manifest'], $page);
            $last = $page === 0 ? null : json_decode($compiler->load('tail-'.($page - 1)), true, 8, JSON_THROW_ON_ERROR);
            foreach ($records as $record) {
                AddressListFormat::interval($record);
                AddressListFormat::require(AddressListFormat::follows($record, $last));
                $last = $record;
            }
            $compiler->save('tail-'.$page, json_encode($last, JSON_THROW_ON_ERROR));
            $compiler->save('page-'.$page, json_encode($records, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (++$stage['page'] === $stage['manifest']['page_count']) {
                $stage['phase'] = 'compile';
            }
        }

        return false;
    }

    private function compile(AddressListCompiler $compiler, array &$stage, ?array $previous, string $execution, int $deadline): void
    {
        $cursor = isset($stage['cursor']) ? json_decode($compiler->load($stage['cursor']), true, 32, JSON_THROW_ON_ERROR) : AddressListCompiler::begin();
        $phase = $cursor['phase'];
        for ($i = 0; $i < 32 && $cursor['phase'] === $phase && hrtime(true) < $deadline; $i++) {
            $compiler->step($cursor, $stage['manifest'], $previous);
        }
        if ($cursor['phase'] === 'done') {
            $stage['roots'] = $cursor['roots'];
            $stage['exemptionDigest'] = $cursor['exemptionDigest'];
            $stage['phase'] = 'verify';
        } else {
            $stage['sequence'] = 1 - ($stage['sequence'] ?? 0);
            $stage['cursor'] = 'cursor-'.$execution.'-'.$stage['sequence'];
            $compiler->save($stage['cursor'], json_encode($cursor, JSON_THROW_ON_ERROR));
        }
    }

    private function verify(array &$stage, array &$state, int $deadline): bool
    {
        $index = new AddressListIndex($this->store, $this->scope);
        $stage['root'] ??= 0;
        $stage['path'] ??= [];
        $roots = array_values($stage['roots']);
        try {
            $verified = $index->verify($roots[$stage['root']], $stage['path'], $deadline);
        } catch (\UnexpectedValueException $e) {
            // Eviction during revalidation requires a full download, even for the same version.
            if (! isset($state['active'])) {
                throw $e;
            }
            self::retireActive($state);
            self::discard($state);
            $state['refresh'] = 0;

            return false;
        }
        if ($verified) {
            $stage['root']++;
        }
        if ($stage['root'] === count($roots)) {
            AddressListFormat::require($stage['manifest']['expires_at'] > time());
            $active = array_intersect_key($stage, array_flip(['manifest', 'roots', 'exemptionDigest']));
            self::retireActive($state);
            self::discard($state);
            foreach ($active['roots'] as $root) {
                if (isset($root['directory'])) {
                    unset($state['retired'][$root['directory']]);
                }
            }
            $state['active'] = $active;
            $state['refresh'] = $active['manifest']['refresh_after'];
            unset($state['gone']);

            return true;
        }

        return false;
    }
}
