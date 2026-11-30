<?php

namespace App\Notifications;

use App\Models\Auction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Wave 1 (E1) - "you have been outbid".
 *
 * Sent to the previous highest bidder when another client places a
 * higher bid (dispatched from BidService, AFTER the bid transaction
 * has committed - never inside it). Queued (ShouldQueue) so the bid
 * response is never delayed by mail sending; with
 * QUEUE_CONNECTION=database + after_commit the job only runs after
 * the bid is safely stored.
 */
class OutbidNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Auction $auction,
        public float $newBidAmount,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('تم التفوق على مزايدتك في مزاد: '.$this->auction->title)
            ->greeting('مرحبًا '.$notifiable->name)
            ->line('تم وضع مزايدة جديدة بقيمة '.$this->newBidAmount.' على المزاد "'.$this->auction->title.'"، وتفوقت على مزايدتك.')
            ->line('السعر الحالي الآن: '.$this->newBidAmount.'.')
            ->line('يمكنك العودة والمزايدة مرة أخرى قبل انتهاء المزاد.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'outbid',
            'auction_id' => $this->auction->id,
            'auction_title' => $this->auction->title,
            'bid_amount' => $this->newBidAmount,
        ];
    }
}
