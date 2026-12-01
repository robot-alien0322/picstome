<?php

namespace App\Notifications;

use App\Models\PrintOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;

/** Eugene fork print store: tells the photographer a client paid for prints (waiting for approval). */
class PrintOrderPaid extends Notification
{
    use Queueable;

    public function __construct(public PrintOrder $order) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order = $this->order;
        $mail = (new MailMessage)
            ->subject(__('New print order :number', ['number' => $order->number()]))
            ->greeting(__('New print order!'))
            ->line(__(':name paid $:total for prints from ":gallery".', [
                'name' => $order->customer_name ?: __('A client'),
                'total' => number_format($order->total_cents / 100, 2),
                'gallery' => $order->gallery?->name ?? '',
            ]));

        foreach ($order->items as $item) {
            $mail->line($item->copies.' × '.$item->description);
        }

        $url = Route::has('prints.orders') ? route('prints.orders') : route('settings.prints');

        return $mail->action(__('Review and approve'), $url)
            ->line(__('Nothing goes to the lab until you approve it.'));
    }

    public function toArray(object $notifiable): array
    {
        return ['print_order_id' => $this->order->id];
    }
}
