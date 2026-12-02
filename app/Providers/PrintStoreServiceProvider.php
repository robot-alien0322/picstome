<?php

namespace App\Providers;

use App\Models\Gallery;
use App\Models\PrintPriceSheet;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Print store (Eugene fork): Prodigi lab products, price sheets, client print orders.
 * Kept in its own provider + routes file so upstream Picstome updates rarely conflict with it.
 */
class PrintStoreServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gallery::resolveRelationUsing('printPriceSheet', fn (Gallery $gallery) => $gallery->belongsTo(PrintPriceSheet::class, 'print_price_sheet_id'));

        $this->app->booted(function () {
            if (! $this->app->routesAreCached()) {
                Route::middleware('web')->group(base_path('routes/print-store.php'));
            }

            if (config('fork.prints.enabled')) {
                // Lab prices change rarely; refresh weekly (Monday 04:10).
                $schedule = $this->app->make(Schedule::class);
                $schedule->command('prints:sync-costs')->weeklyOn(1, '04:10')->withoutOverlapping();
                $schedule->command('prints:refresh-orders')->hourlyAt(17)->withoutOverlapping();
                // Orders whose add/cancel window is over go to the lab (skips itself when PRINTS_AUTO_SUBMIT=false).
                $schedule->command('prints:send-due')->everyFifteenMinutes()->withoutOverlapping();
            }
        });
    }
}
