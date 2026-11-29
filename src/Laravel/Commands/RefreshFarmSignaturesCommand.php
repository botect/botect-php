<?php

declare(strict_types=1);

namespace Botect\Laravel\Commands;

use Botect\Botect;
use Illuminate\Console\Command;

final class RefreshFarmSignaturesCommand extends Command
{
    protected $signature = 'botect:refresh-farm-signatures {--dispatch}';

    protected $description = 'Refresh the farm signatures Botect has flagged for this project';

    public function handle(Botect $botect): int
    {
        $ok = $this->option('dispatch') ? $botect->dispatchFarmSignatureRefresh() : $botect->refreshFarmSignatures();
        $this->line($ok ? 'Challenge list refresh accepted.' : 'Challenge list refresh unavailable.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
