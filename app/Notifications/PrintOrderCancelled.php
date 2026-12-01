<?php

namespace App\Notifications;

use App\Models\PrintOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Eugene fork print store: tells the client an order was cancelled (and refunded). */
class PrintOrderCancelled extends Notification
{
    use Queueable;

    public function __construct(public PrintOrder $order, public bool $refunded) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('Your print order :number was cancelled', ['number' => $this->order->number()]))
            ->line(__('Your print order :number has been cancelled.', ['number' => $this->order->number()]));

        if ($this->order->notes) {
            $mail->line($this->order->notes);
        }

        if ($this->refunded) {
            $mail->line(__('You have been refunded $:total. It can take 5 to 10 business days to show on your statement.', [
                'total' => number_format($this->order->total_cents / 100, 2),
            ]));
        }

        return $mail->line(__('Questions? Just reply to this email.'));
    }
}
