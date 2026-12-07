<?php

declare(strict_types=1);

namespace Botect\Laravel;

/**
 * Whether server ingest is on. An explicit true or false in `botect.server_ingest_enabled` decides it. Left unset
 * (null), it is on whenever tracking or farm signatures are on: both need it, and neither does anything without it.
 */
final class ServerIngest
{
    public static function enabled(): bool
    {
        $explicit = config('botect.server_ingest_enabled');
        if ($explicit !== null) {
            return (bool) $explicit;
        }

        return (bool) config('botect.tracking.enabled') || (bool) config('botect.enforcement.farm_signatures.enabled');
    }
}
