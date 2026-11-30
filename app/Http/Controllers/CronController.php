<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;

/**
 * InfinityFree deploy: cron entry points.
 *
 * Shared hosting has no daemon queue worker and no `crontab`.
 * These two token-protected GET routes were built for an external
 * cron service to hit:
 *
 *   GET /cron/schedule/{token}  — runs `schedule:run` (the
 *       seven scheduled jobs: close auctions every minute,
 *       publish scheduled auctions every minute, expire unpaid
 *       orders every 15 minutes, ending-soon / price-alert /
 *       payment-reminder hourly, prune weekly).
 *   GET /cron/queue/{token}     — drains the database queue
 *       (`queue:work --stop-when-empty`): queued jobs (win /
 *       outbid notifications, mail) only RUN when a worker
 *       processes them, and on shared hosting this route IS
 *       the worker.
 *
 * NOTE (2026-11-28): an external cron service CANNOT reach these
 * routes on InfinityFree free hosting — its JavaScript
 * bot-challenge (aes.js) answers every non-browser request with
 * the challenge HTML (200), so cron-job.org's runs never executed
 * the endpoints. The live trigger is now
 * RunSchedulerOnTraffic (visitor traffic, at most once a minute).
 * These routes still work — they are the manual/server-side way
 * to run the same two steps, and the test suite covers them.
 *
 * The token must equal CRON_TOKEN (constant-time compare). An
 * empty CRON_TOKEN disables both routes entirely (404).
 */
class CronController extends Controller
{
    public function schedule(string $token): JsonResponse
    {
        if (! $this->tokenValid($token)) {
            abort(404);
        }

        Artisan::call('schedule:run');

        return response()->json([
            'success' => true,
            'message' => 'Scheduler ran.',
            'data' => ['output' => trim(Artisan::output())],
        ]);
    }

    public function queue(string $token): JsonResponse
    {
        if (! $this->tokenValid($token)) {
            abort(404);
        }

        Artisan::call('queue:work', [
            '--stop-when-empty' => true,
            '--tries' => 3,
            '--max-time' => 50,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Queue drained.',
            'data' => ['output' => trim(Artisan::output())],
        ]);
    }

    private function tokenValid(string $token): bool
    {
        $expected = (string) config('deploy.cron_token', '');

        return $expected !== '' && hash_equals($expected, $token);
    }
}
