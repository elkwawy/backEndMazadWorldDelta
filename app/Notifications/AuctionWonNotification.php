<?php

namespace App\Notifications;

use App\Models\Auction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Wave 1 (E1) - "you won the auction".
 *
 * Sent to the winner when CloseExpiredAuctions closes an auction
 * (dispatched AFTER the close transaction has committed - never
 * inside it). Queued (ShouldQueue).
 *
 * Wave 2-A (E2): the optional $orderId / $paymentDeadline carry
 * the order created at close time, so the winner learns the
 * payment deadline from the same notification. Both default to
 * null, keeping the Wave 1 constructor call (new
 * AuctionWonNotification($auction)) working unchanged.
 */
class AuctionWonNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Auction $auction,
        public ?int $orderId = null,
        public ?string $paymentDeadline = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('مبروك! فزت بالمزاد: '.$this->auction->title)
            ->greeting('مرحبًا '.$notifiable->name)
            ->line('مبروك! انتهى المزاد "'.$this->auction->title.'" وفزت به.')
            ->line('السعر النهائي: '.$this->auction->effectivePrice().'.');

        // Wave 2-A (E2): with an order, tell the winner the 24-hour
        // payment deadline and where to confirm the payment.
        if ($this->orderId !== null) {
            $mail->line('تم إنشاء طلب الدفع رقم '.$this->orderId.'. مهلة الدفع 24 ساعة'.($this->paymentDeadline ? ' حتى '.$this->paymentDeadline : '').'.');
            $mail->line('بعد الدفع، أكّد عملية الدفع من صفحة طلباتك بإدخال مرجع الدفع، وسيؤكد فريق المنصة استلامه.');
        } else {
            $mail->line('سيتواصل معك فريق المنصة لاستكمال خطوات الاستلام والدفع.');
        }

        return $mail;
    }

    public function toArray(object $notifiable): array
    {
        $data = [
            'type' => 'won',
            'auction_id' => $this->auction->id,
            'auction_title' => $this->auction->title,
            'bid_amount' => (float) ($this->auction->effectivePrice() ?? 0),
        ];

        // Wave 2-A (E2): order data, only when an order was created.
        if ($this->orderId !== null) {
            $data['order_id'] = $this->orderId;
            $data['payment_deadline'] = $this->paymentDeadline;
        }

        return $data;
    }
}
