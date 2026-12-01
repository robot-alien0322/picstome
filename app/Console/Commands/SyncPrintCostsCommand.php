<?php

namespace App\Console\Commands;

use App\Services\Prints\PrintCatalog;
use Illuminate\Console\Command;

/** Eugene fork print store: refresh lab costs and shipping estimates from Prodigi. */
class SyncPrintCostsCommand extends Command
{
    protected $signature = 'prints:sync-costs';

    protected $description = 'Refresh print product costs and shipping estimates from Prodigi';

    public function handle(PrintCatalog $catalog): int
    {
        $catalog->ensureProducts();
        $result = $catalog->syncCosts();

        $this->info("Updated {$result['updated']} product(s).");
        foreach ($result['failed'] as $sku => $error) {
            $this->warn("  {$sku}: {$error}");
        }

        return $result['failed'] && ! $result['updated'] ? self::FAILURE : self::SUCCESS;
    }
}
