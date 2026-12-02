<?php

declare(strict_types=1);

namespace Botect\Actions;

use Botect\AddressListDecision;
use Botect\ClientIp;
use Botect\Configuration;
use Botect\Contracts\AddressListStore;
use Botect\Contracts\Dispatcher;
use Botect\Support\AddressListIndex;
use Botect\Support\IpRangeSet;
use Throwable;

final readonly class MatchAddressListAction
{
    public function __construct(private Configuration $config, private AddressListStore $store) {}

    public function execute(?ClientIp $client, ?bool $loggedIn, Dispatcher $dispatcher): AddressListDecision
    {
        $allow = new AddressListDecision;
        if (! $this->config->addressListsEnabled || $loggedIn !== false || $client === null || $client->inferred) {
            return $allow;
        }
        $ip = IpRangeSet::address($client->ip);
        if (! $this->globallyRoutable($ip)) {
            return $allow;
        }
        $scope = $this->config->enforcementScope();
        $state = $this->store->read($scope);
        $refresh = new RefreshAddressListsAction($this->config, $this->store);
        if ($this->store->persistent() && RefreshAddressListsAction::due($state)) {
            $refresh->dispatch($dispatcher, true);
        }
        $active = $state['active'] ?? null;
        $now = time();
        if ($active === null || $active['manifest']['expires_at'] <= $now) {
            return $allow;
        }
        $index = new AddressListIndex($this->store, $scope);
        try {
            $reason = $index->lookup($active['roots']['hosts'], 'hosts', $ip, $now)
                ?? $index->lookup($active['roots']['farms'], 'farms', $ip, $now);
            if ($reason === null || $index->lookup($active['roots']['exemptions'], 'exemptions', $ip, $now) !== null) {
                return $allow;
            }

            return new AddressListDecision($reason === 'block_address' ? $this->config->addressListBlockAction : 'challenge', $reason);
        } catch (Throwable) {
            $refresh->repair($active);

            return $allow;
        }
    }

    private function globallyRoutable(string $ip): bool
    {
        $mapped = str_starts_with($ip, str_repeat("\0", 10)."\xff\xff");
        $address = $mapped ? substr($ip, 12) : $ip;
        if (! filter_var(inet_ntop($address), FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return false;
        }
        if ($mapped) {
            // The global-range flag still accepts multicast and the deprecated 6to4 relay range.
            return ord($address[0]) < 224 && substr($address, 0, 3) !== "\xc0\x58\x63";
        }

        // Global unicast allocation or the well-known NAT64 prefix. Exclude documentation 3fff::/20.
        return str_starts_with($ip, hex2bin('0064ff9b0000000000000000'))
            || ((ord($ip[0]) & 0xE0) === 0x20 && ! (substr($ip, 0, 2) === "\x3f\xff" && ord($ip[2]) < 16));
    }
}
