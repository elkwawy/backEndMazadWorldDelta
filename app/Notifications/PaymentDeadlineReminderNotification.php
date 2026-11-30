<?php

namespace App\Notifications;

use App\Models\Auction;
use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * High fixes (H8) - "your payment deadline is almost up".
 *
 * Sent by RemindPaymentDeadline (hourly) to the winner of a
 * pending order whose payment_deadline is within one hour and
 * who has not been reminded yet (orders.reminder_sent_at).
 * Queued (ShouldQueue), database + mail, Arabic copy like the
 * other E1/E2 notifications.
 */
class PaymentDeadlineReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Order $order,
        public Auction $auction,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('تذكير: مهلة الدفع تنتهي قريبًا: '.$this->auction->title)
            ->greeting('مرحبًا '.$notifiable->name)
            ->line('فزت بالمزاد "'.$this->auction->title.'" ولم يتم تأكيد الدفع بعد.')
            ->line('المبلغ المستحق: '.($this->order->amount).'.')
            ->line('مهلة الدفع تنتهي '.$this->order->payment_deadline->format('Y-m-d H:i').' (أقل من ساعة). بعد انتهائها يُعرض المزاد على المزايد التالي.')
            ->line('أكّد عملية الدفع من صفحة طلباتك بإدخال مرجع الدفع، وسيؤكد فريق المنصة استلامه.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'payment_reminder',
            'order_id' => $this->order->id,
            'auction_id' => $this->auction->id,
            'auction_title' => $this->auction->title,
            'amount' => (float) $this->order->amount,
            'payment_deadline' => $this->order->payment_deadline?->toDateTimeString(),
        ];
    }
}
