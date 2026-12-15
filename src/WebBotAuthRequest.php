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
     */
    public static function capture(string $method, string $scheme, string $authority, array $headers): ?self
    {
        $payload = WebBotAuthHeaders::extract($method, $scheme, $authority, $headers);

        return $payload === null ? null : new self($payload);
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        return $this->payload;
    }
}
