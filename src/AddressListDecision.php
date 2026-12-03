<?php

declare(strict_types=1);

namespace Botect;

final readonly class AddressListDecision
{
    public function __construct(public string $action = 'allow', public ?string $reason = null) {}
}
