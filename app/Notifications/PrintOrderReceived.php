<?php

namespace App\Notifications;

use App\Models\PrintOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Eugene fork print store: the client's receipt, with the add-or-cancel deadline and a link to the order. */
class PrintOrderReceived extends Notification
{
    use Queueable;

    public function __construct(public PrintOrder $order, public bool $added = false) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order = $this->order;
        $mail = (new MailMessage)
            ->subject($this->added
                ? __('Prints added to your order :number', ['number' => $order->number()])
                : __('Your print order :number', ['number' => $order->number()]))
            ->greeting(__('Thank you!'))
            ->line($this->added
                ? __('Your new prints were added to order :number and will ship in the same box.', ['number' => $order->number()])
                : __('We got your print order :number.', ['number' => $order->number()]));

        foreach ($order->items as $item) {
            $mail->line($item->copies.' × '.$item->description);
        }
        $mail->line(__('Total paid: $:total', ['total' => number_format($order->total_cents / 100, 2)]));

        if ($order->cancel_until && $order->gallery) {
            $mail->line(__('Want to add more prints or change your mind? You can add to this order or cancel it for a full refund until :deadline. After that it goes to the print lab.', [
                'deadline' => $order->cancel_until->timezone(config('fork.display_timezone'))->format('l, M j \a\t g:i a T'),
            ]))->action(__('View your order'), route('shares.prints.order', ['gallery' => $order->gallery, 'order' => $order]));
        }

        return $mail->line(__('You\'ll get another email with tracking when it ships. Questions? Just reply to this email.'));
    }
}
