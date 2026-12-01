<?php

namespace App\Jobs;

use App\Models\PrintOrder;
use App\Services\Prints\PrintFulfillment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Eugene fork print store: make an approved order's print files and send it to Prodigi. */
class SubmitPrintOrder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public int $orderId) {}

    public function handle(PrintFulfillment $fulfillment): void
    {
        if ($order = PrintOrder::find($this->orderId)) {
            $fulfillment->submit($order);
        }
    }
}
