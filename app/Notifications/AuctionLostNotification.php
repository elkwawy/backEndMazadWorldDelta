<?php

namespace App\Notifications;

use App\Models\Auction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Wave 1 (E1) - "you lost the auction".
 *
 * Sent to every distinct losing bidder when CloseExpiredAuctions
 * closes an auction (dispatched AFTER the close transaction has
 * committed - never inside it). Queued (ShouldQueue).
 */
class AuctionLostNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Auction $auction,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('انتهى المزاد: '.$this->auction->title)
            ->greeting('مرحبًا '.$notifiable->name)
            ->line('انتهى المزاد "'.$this->auction->title.'" وفاز به مزايد آخر.')
            ->line('السعر النهائي: '.$this->auction->effectivePrice().'.')
            ->line('تابع مزادات أخرى مشابهة على المنصة، وحظ أوفر في المرة القادمة.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'lost',
            'auction_id' => $this->auction->id,
            'auction_title' => $this->auction->title,
            'bid_amount' => (float) ($this->auction->effectivePrice() ?? 0),
        ];
    }
}
