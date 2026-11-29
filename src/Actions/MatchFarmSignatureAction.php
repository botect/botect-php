<?php

declare(strict_types=1);

namespace Botect\Actions;

use Botect\FarmSignatureList;
use Botect\ClientIp;
use Botect\Configuration;
use Botect\FarmSignatureDecision;
use Botect\Support\HeaderSignature;
use Botect\Support\IpRangeSet;

final readonly class MatchFarmSignatureAction
{
    public function __construct(private Configuration $configuration) {}

    public function eligible(string $method, ?ClientIp $clientIp, ?bool $loggedIn, bool $htmlNavigation, bool $excluded): bool
    {
        return $this->configuration->farmSignaturesEnabled && $this->configuration->serverIngestEnabled
            && strtoupper($method) === 'GET' && $htmlNavigation && ! $excluded && $loggedIn === false
            && $clientIp !== null && ! $clientIp->inferred && IpRangeSet::publicAddress($clientIp->ip);
    }

    public function execute(?FarmSignatureList $snapshot, string $method, array $headerNames, ?ClientIp $clientIp, ?bool $loggedIn, bool $htmlNavigation, bool $excluded): FarmSignatureDecision
    {
        if (! $this->eligible($method, $clientIp, $loggedIn, $htmlNavigation, $excluded) || $snapshot === null || ! $snapshot->usable()) {
            return new FarmSignatureDecision;
        }
        $signature = HeaderSignature::hash($headerNames);
        if (! $snapshot->hasSignature($signature) || $snapshot->exempt($clientIp->ip)) {
            return new FarmSignatureDecision;
        }

        return new FarmSignatureDecision($this->configuration->farmSignatureAction, 'farm_signature', $signature);
    }
}
