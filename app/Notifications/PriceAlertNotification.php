<?php

namespace App\Notifications;

use App\Models\Auction;
use App\Models\PriceAlert;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Wave Final (I2) - "an auction matching your price alert appeared".
 *
 * Sent by the hourly CheckPriceAlerts job when a newly created
 * active auction matches one of the client's active alerts
 * (category and/or keyword, price at or below their max). Queued
 * (ShouldQueue) like the other notifications. The job deduplicates:
 * a client gets at most one notification of this type per auction,
 * even if several of their alerts match it.
 */
class PriceAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public PriceAlert $alert,
        public Auction $auction,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // Low fixes (L8): the price in force comes from the
        // model helper now.
        $price = $this->auction->effectivePrice();

        return (new MailMessage)
            ->subject('تنبيه سعر: مزاد جديد ضمن حدك: '.$this->auction->title)
            ->greeting('مرحبًا '.$notifiable->name)
            ->line('ظهر مزاد جديد يطابق تنبيه السعر الخاص بك: "'.$this->auction->title.'".')
            ->line('السعر الحالي: '.$price.' (حدك الأقصى: '.$this->alert->max_price.').')
            ->line('سارع بالمزايدة قبل انتهاء المزاد.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'price_alert',
            'auction_id' => $this->auction->id,
            'auction_title' => $this->auction->title,
            'price_alert_id' => $this->alert->id,
            'price' => $this->auction->effectivePrice(),
            'max_price' => $this->alert->max_price,
        ];
    }
}
