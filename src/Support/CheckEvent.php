<?php

declare(strict_types=1);

namespace Botect\Support;

final class CheckEvent
{
    public const EVENTS = ['signup', 'login', 'order', 'password_reset', 'profile_update', 'custom'];

    public static function valid(mixed $event, mixed $name): bool
    {
        return $event === 'custom'
            ? is_string($name) && preg_match('/\A[a-z][a-z0-9_-]{0,47}\z/', $name) && ! in_array($name, self::EVENTS, true)
            : $name === null && in_array($event, self::EVENTS, true);
    }
}
