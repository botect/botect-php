<?php

declare(strict_types=1);

namespace Botect;

final readonly class Admission
{
    private function __construct(public string $decision, public string $reason, public ?int $retryAfterMs, public ?string $requestId) {}

    public static function retry(string $reason = 'ticket_missing'): self
    {
        return new self('retry', $reason, 250, null);
    }

    public static function unavailable(string $requestId): self
    {
        return new self('unavailable', 'unavailable', null, $requestId);
    }

    public static function fromArray(array $data, string $requestId): self
    {
        $decision = $data['decision'] ?? null;
        $reason = $data['reason'] ?? null;
        $reasons = match ($decision) {
            'admit' => ['verified', 'trusted'],
            'deny' => ['webdriver', 'headless_ua'],
            'retry' => ['invalid_payload', 'request_conflict', 'ticket_missing', 'ticket_mismatch', 'ticket_spent', 'ticket_expired', 'js_failed'],
            default => [],
        };
        $retry = $decision === 'retry';
        if (! in_array($reason, $reasons, true) || count($data) !== ($retry ? 3 : 2)
            || ($retry && ($data['retry_after_ms'] ?? null) !== 250)) {
            return self::unavailable($requestId);
        }

        return new self($decision, $reason, $data['retry_after_ms'] ?? null, $requestId);
    }
}
