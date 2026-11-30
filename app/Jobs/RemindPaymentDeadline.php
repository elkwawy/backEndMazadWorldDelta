<?php

namespace App\Jobs;

use App\Models\Client;
use App\Models\Order;
use App\Notifications\PaymentDeadlineReminderNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * High fixes (H8) - remind winners whose payment deadline is
 * almost up.
 *
 * Runs from the scheduler every hour (see routes/console.php).
 * Before this job existed, a winner was told about the 24-hour
 * deadline exactly ONCE (the "won" notification at close time)
 * and never reminded again - a winner who forgot simply lost
 * the auction to the runner-up flow for no reason.
 *
 * For each order still 'pending_payment' whose deadline is
 * within the next hour (and still in the future) and that has
 * never been reminded (reminder_sent_at IS NULL):
 *   - notify the client (database + mail, Arabic);
 *   - stamp reminder_sent_at = now() so a later run never
 *     reminds the same order again.
 * The stamp is written AFTER the notification is dispatched: if
 * dispatching fails, the order stays un-reminded and the next
 * hourly run retries it. The job is idempotent by construction.
 */
class RemindPaymentDeadline implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        if (! config('notifications.enabled')) {
            return;
        }

        Order::where('status', 'pending_payment')
            ->whereNull('reminder_sent_at')
            ->where('payment_deadline', '>', now())
            ->where('payment_deadline', '<=', now()->addHour())
            ->chunkById(100, function ($orders) {
                foreach ($orders as $order) {
                    $client = $order->client_id !== null
                        ? Client::find($order->client_id)
                        : null;

                    $auction = $order->auction;

                    if (! $client || ! $auction) {
                        continue;
                    }

                    $client->notify(new PaymentDeadlineReminderNotification($order, $auction));

                    $order->update(['reminder_sent_at' => now()]);
                }
            });
    }
}
