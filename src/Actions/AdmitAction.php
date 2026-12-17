<?php

declare(strict_types=1);

namespace Botect\Actions;

use Botect\Admission;
use Botect\ApiClient;
use Botect\Configuration;
use Botect\Support\AdmissionProof;
use Throwable;

final readonly class AdmitAction
{
    public function __construct(private Configuration $configuration, private ApiClient $api) {}

    public function execute(string $token, string $route, array $context): Admission
    {
        if (! preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $route) || ! is_bool($context['logged_in'] ?? false)) {
            return Admission::retry('invalid_payload');
        }
        $proof = AdmissionProof::verify($this->configuration, $token, $context['proof'] ?? '', $context['cookie'] ?? null, $context['client_ip'] ?? null);
        if ($proof === null) {
            return Admission::retry();
        }

        $id = bin2hex(random_bytes(16));
        try {
            return Admission::fromArray($this->api->admission($token, [
                'route' => $route, 'ip' => $proof->ip, 'logged_in' => $context['logged_in'] ?? false,
                'request_id' => $id, 'proof_id' => $proof->id,
            ]), $id);
        } catch (Throwable) {
            return Admission::unavailable($id);
        }
    }
}
