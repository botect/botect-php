<?php

declare(strict_types=1);

namespace Botect\Actions;

use Botect\ApiClient;
use Botect\Configuration;
use Botect\Contracts\AddressListStore;
use Botect\Contracts\FarmSignatureStore;
use Botect\Contracts\VerdictCache;
use Botect\Delivery;
use Botect\Exceptions\DeliveryException;
use Botect\Operation;

final readonly class DeliverAction
{
    /** Older deliveries are dropped: Botect will not accept them and retrying cannot make them younger. */
    public const MAX_AGE_SECONDS = 3600;

    public function __construct(private ApiClient $client, private VerdictCache $cache, private Configuration $configuration, private ?FarmSignatureStore $farmSignatureStore = null, private ?AddressListStore $addressListStore = null) {}

    public function execute(Delivery $delivery): void
    {
        $this->send($delivery, null);
    }

    /** Deferred address refresh shares the drain's absolute monotonic deadline. */
    public function executeBefore(Delivery $delivery, int $deadline): void
    {
        $this->send($delivery, $deadline);
    }

    private function send(Delivery $delivery, ?int $deadline): void
    {
        if ($delivery->createdAt < time() - self::MAX_AGE_SECONDS) {
            throw DeliveryException::expired(time() - $delivery->createdAt, self::MAX_AGE_SECONDS);
        }
        if ($delivery->operation === Operation::RefreshAddressLists) {
            if ($this->addressListStore !== null) {
                (new RefreshAddressListsAction($this->configuration, $this->addressListStore))->execute($delivery, $this->client, $deadline);
            }

            return;
        }
        if ($delivery->operation === Operation::RefreshFarmSignatures) {
            if ($this->farmSignatureStore !== null) {
                (new RefreshFarmSignaturesAction($this->configuration, $this->farmSignatureStore))->execute($delivery, $this->client);
            }
        } elseif ($delivery->operation === Operation::RefreshVerdict) {
            $loggedIn = $delivery->payload['logged_in'] ?? null;
            $verdict = $this->client->verdict($delivery->sessionToken, $delivery->payload['context'], is_bool($loggedIn) ? $loggedIn : null);
            if ($verdict->available() || $verdict->inconclusive()) {
                $this->cache->put($delivery->payload['cache_key'], $verdict, $this->configuration->verdictTtl);
            }
        } elseif ($delivery->operation === Operation::AssertLoggedIn) {
            $this->client->loggedIn($delivery->sessionToken);
            $this->cache->invalidate($delivery->sessionToken);
        } else {
            $this->client->serverIngest($delivery->operation, $delivery->payload, $delivery->id);
        }
    }
}
