<?php

namespace App\Console\Commands;

use App\Models\PrintOrder;
use App\Services\Prints\PrintFulfillment;
use Illuminate\Console\Command;
use Throwable;

/** Eugene fork print store: check orders at the lab (backup for Prodigi callbacks), hourly. */
class RefreshPrintOrdersCommand extends Command
{
    protected $signature = 'prints:refresh-orders';

    protected $description = 'Update print orders at the lab: status, tracking, shipped emails';

    public function handle(PrintFulfillment $fulfillment): int
    {
        $orders = PrintOrder::where('status', 'submitted')->whereNotNull('prodigi_order_id')->get();
        foreach ($orders as $order) {
            try {
                $fulfillment->refresh($order);
                $order->refresh();
                $this->line("{$order->number()}: {$order->status} ({$order->prodigi_status})");
            } catch (Throwable $e) {
                $this->warn("{$order->number()}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
