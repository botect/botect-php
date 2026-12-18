<?php

declare(strict_types=1);

namespace Botect;

use Botect\Support\WebBotAuthHeaders;

final readonly class WebBotAuthRequest
{
    /** @param array<string, mixed> $payload */
    private function __construct(private array $payload) {}

    /**
     * Supply the trusted effective authority and original request headers.
     *
     * @param  array<string, string|list<string>>  $headers
     * @param  list<string>|null  $allowedHosts  The site's own hosts. Required to forward anything: null or an empty list forwards nothing.
     */
    public static function capture(string $method, string $scheme, string $authority, array $headers, ?array $allowedHosts = null): ?self
    {
        $payload = WebBotAuthHeaders::extract($method, $scheme, $authority, $headers);
        if ($payload === null || $allowedHosts === null || ! WebBotAuthHeaders::hostAllowed($payload['authority'], $allowedHosts)) {
            return null;
        }

        return new self($payload);
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        return $this->payload;
    }
}
