<?php

namespace App\Notifications;

use App\Models\PrintOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;

/** Eugene fork print store: tells the photographer a client paid for prints (or added to an order). */
class PrintOrderPaid extends Notification
{
    use Queueable;

    public function __construct(public PrintOrder $order, public ?PrintOrder $addon = null) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order = $this->order;
        $mail = $this->addon
            ? (new MailMessage)
                ->subject(__('Prints added to order :number', ['number' => $order->number()]))
                ->greeting(__('More prints!'))
                ->line(__(':name added $:added of prints to order :number (now $:total).', [
                    'name' => $order->customer_name ?: __('A client'),
                    'added' => number_format($this->addon->total_cents / 100, 2),
                    'number' => $order->number(),
                    'total' => number_format($order->total_cents / 100, 2),
                ]))
            : (new MailMessage)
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

        $deadline = $order->cancel_until?->timezone(config('fork.display_timezone'))->format('D, M j g:i a T');

        return $mail->action(__('View print orders'), $url)
            ->line(config('fork.prints.auto_submit')
                ? __('The client can add prints or cancel until :deadline. After that it goes to the lab on its own, once Stripe has paid you out. Hold or cancel it from Print orders if something looks off.', ['deadline' => $deadline])
                : __('The client can add prints or cancel until :deadline. Nothing goes to the lab until you approve it.', ['deadline' => $deadline]));
    }

    public function toArray(object $notifiable): array
    {
        return ['print_order_id' => $this->order->id];
    }
}
