<?php

namespace App\Notifications;

use App\Models\Auction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Wave 1 (E1) - "an auction you follow/bid on ends soon".
 *
 * Sent by the hourly NotifyEndingSoonAuctions job for active
 * auctions ending within the next hour, to distinct clients who
 * watchlisted them or bid on them. The job deduplicates: a client
 * who already has an UNREAD notification of this type for the same
 * auction is skipped, so one auction produces at most one unread
 * ending-soon notification per client. Queued (ShouldQueue).
 */
class AuctionEndingSoonNotification extends Notification implements ShouldQueue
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
            ->subject('المزاد ينتهي قريبًا: '.$this->auction->title)
            ->greeting('مرحبًا '.$notifiable->name)
            ->line('المزاد "'.$this->auction->title.'" ينتهي خلال أقل من ساعة.')
            ->line('السعر الحالي: '.$this->auction->effectivePrice().'.')
            ->line('هذه فرصتك الأخيرة للمزايدة قبل إغلاق المزاد.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'ending_soon',
            'auction_id' => $this->auction->id,
            'auction_title' => $this->auction->title,
            'end_time' => $this->auction->end_time ? $this->auction->end_time->toIso8601String() : null,
        ];
    }
}
