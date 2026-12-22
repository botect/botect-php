<?php

declare(strict_types=1);

namespace Botect\Support;

final class CheckRequestId
{
    public static function generate(): string
    {
        return sprintf('%012x', (int) (microtime(true) * 1000)).bin2hex(random_bytes(10));
    }

    public static function valid(string $id): bool
    {
        return preg_match('/\A[a-f0-9]{32}\z/', $id) === 1;
    }
}
