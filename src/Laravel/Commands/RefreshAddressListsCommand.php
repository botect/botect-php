<?php

declare(strict_types=1);

namespace Botect\Laravel\Commands;

use Botect\Botect;
use Illuminate\Console\Command;

final class RefreshAddressListsCommand extends Command
{
    protected $signature = 'botect:refresh-address-lists {--dispatch}';

    protected $description = 'Refresh the local address lists for this project';

    public function handle(Botect $botect): int
    {
        $ok = $this->option('dispatch') ? $botect->dispatchAddressListRefresh() : $botect->refreshAddressLists();
        $this->line($ok ? 'Address list refresh accepted.' : 'Address list refresh unavailable.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
