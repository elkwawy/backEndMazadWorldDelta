<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * InfinityFree deploy: run the scheduler on real visitor traffic.
 *
 * InfinityFree free hosting has no cron feature, and its free tier
 * serves a JavaScript bot-challenge (aes.js, __test cookie) to every
 * non-browser HTTP client. That broke the original plan of an
 * external cron service (cron-job.org): its requests got the
 * challenge HTML with a 200 status instead of the endpoints' JSON,
 * so the scheduler and the queue were never triggered from outside
 * — verified 2026-11-28 by reading the saved response bodies.
 *
 * Real browsers pass the challenge automatically, so every genuine
 * visit to the site or dashboard DOES reach Laravel. This
 * middleware uses that traffic as the clock: at most once a minute
 * (cache timestamp, claimed before running so concurrent requests
 * cannot duplicate the run) it executes the same two steps the
 * /cron/* endpoints do — `schedule:run` (close expired auctions,
 * publish scheduled auctions, expire unpaid orders, reminders,
 * price alerts, prune) and `queue:work --stop-when-empty` (drain
 * the database queue: win/outbid notifications, mail).
 *
 * Honest limits:
 * - Granularity is visitor traffic, not wall-clock time. If nobody
 *   visits for an hour, nothing closes for an hour; a quiet night
 *   means auctions close late by up to the quiet period. The first
 *   visitor after a quiet period also pays the cost of the run
 *   (schedule:run is ~35 ms; the queue drain is capped at 10 s).
 * - Skipped for non-GET requests, for the /cron/* and /install/*
 *   routes themselves (they already do this work / must stay
 *   one-time), for the /up health check, and — unless a test opts
 *   in via config('deploy.traffic_scheduler_in_tests') — for the
 *   test suite, so the 300+ feature tests stay fast and isolated.
 */
class RunSchedulerOnTraffic
{
    public function handle(Request $request, Closure $next): Response
    {
        // Run BEFORE the response so the request itself reads fresh
        // data (auction lists, statuses) instead of pre-close data.
        $this->runDueWork($request);

        return $next($request);
    }

    private function runDueWork(Request $request): void
    {
        // In the test suite the middleware is opt-in via config (see
        // the class docblock). Note the order matters:
        // runningInConsole() is true under PHPUnit (CLI SAPI), so
        // it must NOT be checked before this opt-in.
        if (app()->runningUnitTests() && ! config('deploy.traffic_scheduler_in_tests', false)) {
            return;
        }

        if (! $request->isMethod('get')) {
            return;
        }

        if ($request->is('cron/*', 'install/*', 'up')) {
            return;
        }

        $key = 'traffic_scheduler_last_run';

        if ((int) Cache::get($key, 0) > time() - 60) {
            return;
        }

        // Claim this minute first: a second concurrent visitor sees
        // the fresh timestamp and skips, so the run is not doubled.
        Cache::put($key, time(), 120);

        try {
            Artisan::call('schedule:run');
            $scheduleOutput = trim(Artisan::output());

            Artisan::call('queue:work', [
                '--stop-when-empty' => true,
                '--tries' => 3,
                '--max-time' => 10,
            ]);
            $queueOutput = trim(Artisan::output());

            Log::info('Traffic scheduler ran.', [
                'schedule' => $scheduleOutput,
                'queue' => $queueOutput,
            ]);

            // The live server runs with LOG_LEVEL=warning, so the
            // info line above never reaches laravel.log there — the
            // run would be invisible. The status file is the
            // observable proof instead: it records the last run
            // time and both outputs, and is readable without
            // depending on the log level.
            Storage::disk('local')->put('traffic-scheduler-last-run.json', json_encode([
                'ran_at' => now()->toDateTimeString(),
                'schedule' => $scheduleOutput,
                'queue' => $queueOutput,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $e) {
            // Never break a visitor's request because the scheduler
            // failed; the next visitor retries a minute later.
            Log::warning('Traffic scheduler failed.', ['error' => $e->getMessage()]);
        }
    }
}
