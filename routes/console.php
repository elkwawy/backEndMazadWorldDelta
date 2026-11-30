<?php

use App\Jobs\CheckPriceAlerts;
use App\Jobs\CloseExpiredAuctions;
use App\Jobs\ExpireUnpaidOrders;
use App\Jobs\NotifyEndingSoonAuctions;
use App\Jobs\PruneStaleData;
use App\Jobs\PublishScheduledAuctions;
use App\Jobs\RemindPaymentDeadline;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

// Phase 1 (moved here from app/Console/Kernel.php in Phase 4):
// close expired auctions and pick winners, every minute. Requires
// the Laravel scheduler cron on the server:
// * * * * * php /path/to/artisan schedule:run
Schedule::job(new CloseExpiredAuctions)->everyMinute();

// Wave 1 (E1): warn clients about auctions ending within the next
// hour (watchlisted or bid on). The job itself deduplicates, so a
// client gets at most one unread ending-soon notification per
// auction. Same cron requirement as above.
Schedule::job(new NotifyEndingSoonAuctions)->hourly();

// Wave 2-A (E2): expire unpaid orders (24h deadline) and offer
// the auction to the runner-up.
// Medium fixes (M4): every 15 minutes instead of hourly - an
// hourly sweep let a winner hold the auction up to an hour past
// their deadline (and let a client confirm payment up to an hour
// late, before confirmPayment's own deadline check existed).
// A 15-minute sweep is never more than 15 minutes late, and the
// runner-up offer is time-sensitive: every hour of delay is an
// hour the runner-up cannot pay in.
Schedule::job(new ExpireUnpaidOrders)->everyFifteenMinutes();

// Wave Final (A5): publish scheduled auctions whose publish time
// and start time have both passed. Every minute, like closing:
// a scheduled auction must go live on time, not up to an hour late.
Schedule::job(new PublishScheduledAuctions)->everyMinute();

// Wave Final (I2): match auctions created in the last hour
// against clients' active price alerts. Hourly is enough: an
// alert is about discovery, not about a deadline, and the job
// deduplicates per client+auction, so a late run never double-notifies.
Schedule::job(new CheckPriceAlerts)->hourly();

// High fixes (H8): remind winners whose 24h payment deadline
// is within one hour and who were never reminded (the job
// stamps orders.reminder_sent_at, so each order is reminded
// at most once). Hourly is enough: the deadline is a 24-hour
// window, so a reminder sent up to an hour early is still a
// last-hour reminder.
Schedule::job(new RemindPaymentDeadline)->hourly();

// Low fixes (L11): weekly maintenance - deactivate auto-bids
// on closed auctions, delete orphan files on the public disk,
// delete notifications older than 90 days (cleanup, not
// archival - see PruneStaleData). Weekly is enough: all three
// are slow accumulations, and the job is idempotent, so a
// missed week (scheduler down) loses nothing.
Schedule::job(new PruneStaleData)->weekly();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
