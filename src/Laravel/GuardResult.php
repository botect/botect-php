<?php

declare(strict_types=1);

namespace Botect\Laravel;

use Botect\Admission;

final readonly class GuardResult
{
    public function __construct(public bool $allowed, public Admission $admission) {}
}
