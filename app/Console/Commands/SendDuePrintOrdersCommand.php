<?php

namespace App\Console\Commands;

use App\Models\PrintOrder;
use App\Services\Prints\PrintFulfillment;
use Illuminate\Console\Command;
use Throwable;

/**
 * Eugene fork print store: send paid orders to the lab once the client's add/cancel window is over
 * and Stripe has released the money. Held orders wait for the photographer.
 */
class SendDuePrintOrdersCommand extends Command
{
    protected $signature = 'prints:send-due';

    protected $description = 'Send print orders to the lab after their cancel window (and once Stripe has paid out)';

    public function handle(PrintFulfillment $fulfillment): int
    {
        if (! config('fork.prints.auto_submit')) {
            $this->line('Automatic sending is off (PRINTS_AUTO_SUBMIT=false).');

            return self::SUCCESS;
        }

        $orders = PrintOrder::where('status', 'paid')->whereNull('parent_id')->whereNull('held_at')
            ->where(fn ($q) => $q->whereNull('cancel_until')->orWhere('cancel_until', '<=', now()))
            ->get();

        foreach ($orders as $order) {
            try {
                $why = $fulfillment->sendIfDue($order);
                $this->line($order->number().': '.match ($why) {
                    null => 'sent to the lab',
                    'funds' => 'waiting for Stripe to release the money ('.$order->fresh()->funds_available_at?->toDateTimeString().')',
                    default => "skipped ({$why})",
                });
            } catch (Throwable $e) {
                $this->warn("{$order->number()}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
