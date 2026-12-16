<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class RenewalPaymentFailed extends Notification
{
    use Queueable;

    /**
     * @param array{number?: string, amount?: string, due_date?: string|null, url?: string|null, final?: bool, authentication?: bool} $data
     */
    public function __construct(private array $data)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $number = $this->data['number'] ?? '';
        $amount = $this->data['amount'] ?? '';
        $due = $this->data['due_date'] ?? null;
        $url = $this->data['url'] ?? null;

        $mail = (new MailMessage)
            ->subject(!empty($this->data['final'])
                ? "Action required: payment failed for invoice {$number}"
                : "Payment due for Motonos invoice {$number}");

        if (!empty($this->data['authentication'])) {
            $mail->line("Your payment for invoice {$number} needs additional authentication before we can collect it.");
        } elseif (!empty($this->data['final'])) {
            $mail->line("We were unable to collect payment of {$amount} for invoice {$number} after several attempts.");
            $mail->line('Please update your payment method to keep your subscription active.');
        } else {
            $mail->line("We could not collect payment of {$amount} for invoice {$number}.");
            $mail->line('We will retry automatically, but you can also pay now to avoid any interruption.');
        }

        if ($due) {
            $mail->line("Due date: {$due}.");
        }
        if ($url) {
            $mail->action('View & pay invoice', $url);
        }

        return $mail->line('If you have already paid, please disregard this message.');
    }
}
