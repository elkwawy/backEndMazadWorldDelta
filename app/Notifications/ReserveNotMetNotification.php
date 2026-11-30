<?php

namespace App\Notifications;

use App\Models\Auction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Wave 2-A (E6) - "the reserve price was not met".
 *
 * Sent to every distinct bidder when CloseExpiredAuctions closes
 * an auction whose highest bid is below its reserve_price: there
 * is no winner, no order, and the auction simply ends. Dispatched
 * AFTER the close transaction has committed - never inside it.
 * Queued (ShouldQueue). The reserve_price VALUE itself is never
 * included - bidders only learn that the reserve was not met.
 */
class ReserveNotMetNotification extends Notification implements ShouldQueue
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
            ->subject('انتهى المزاد دون استيفاء السعر الاحتياطي: '.$this->auction->title)
            ->greeting('مرحبًا '.$notifiable->name)
            ->line('انتهى المزاد "'.$this->auction->title.'" دون أن يستوفي السعر الاحتياطي، فلم يُبع المنتج ولم يُحدَّد فائز.')
            ->line('تابع مزادات أخرى مشابهة على المنصة، وحظ أوفر في المرة القادمة.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'reserve_not_met',
            'auction_id' => $this->auction->id,
            'auction_title' => $this->auction->title,
        ];
    }
}
