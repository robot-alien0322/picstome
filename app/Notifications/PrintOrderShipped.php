<?php

namespace App\Notifications;

use App\Models\PrintOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Eugene fork print store: tells the client their prints shipped, with tracking. */
class PrintOrderShipped extends Notification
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
            ->subject(__('Your prints are on the way (:number)', ['number' => $order->number()]))
            ->greeting(__('Good news!'))
            ->line(__('Your print order :number has shipped.', ['number' => $order->number()]));

        foreach ($order->tracking ?? [] as $t) {
            $mail->line(trim(($t['carrier'] ?? __('Tracking')).': '.($t['number'] ?? '')));
        }

        $first = collect($order->tracking ?? [])->firstWhere('url');
        if ($first) {
            $mail->action(__('Track your package'), $first['url']);
        } elseif ($order->gallery) {
            $mail->action(__('View your order'), route('shares.prints.order', ['gallery' => $order->gallery, 'order' => $order]));
        }

        return $mail->line(__('Thank you for your order!'));
    }
}
