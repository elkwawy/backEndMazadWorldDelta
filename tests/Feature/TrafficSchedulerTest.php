<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * InfinityFree deploy: RunSchedulerOnTraffic.
 *
 * Free hosting has no cron and its JavaScript bot-challenge blocks
 * every external cron service, so the scheduler runs on real
 * visitor traffic instead, at most once a minute (see the
 * middleware). The middleware is OFF by default in the test suite
 * — otherwise all 300+ feature tests would each run schedule:run
 * against the test database — and is opted into per test via
 * config('deploy.traffic_scheduler_in_tests').
 */
class TrafficSchedulerTest extends TestCase
{
    use RefreshDatabase;

    // Like the installer marker in DeployRoutesTest, the status
    // file is written to the REAL local disk in tests (not faked),
    // so setUp/tearDown remove it: a leaked file would make the
    // skip tests pass for the wrong reason.
    protected function setUp(): void
    {
        parent::setUp();

        Storage::disk('local')->delete('traffic-scheduler-last-run.json');
    }

    protected function tearDown(): void
    {
        Storage::disk('local')->delete('traffic-scheduler-last-run.json');

        parent::tearDown();
    }

    public function test_middleware_is_disabled_by_default_in_tests(): void
    {
        $this->get('/')->assertOk();

        $this->assertNull(Cache::get('traffic_scheduler_last_run'));
        $this->assertFalse(Storage::disk('local')->exists('traffic-scheduler-last-run.json'));
    }

    public function test_middleware_runs_schedule_and_queue_on_get_when_opted_in(): void
    {
        config()->set('deploy.traffic_scheduler_in_tests', true);
        Log::spy();

        $this->get('/')->assertOk();

        $this->assertNotNull(Cache::get('traffic_scheduler_last_run'));
        Log::shouldHaveReceived('info')->with('Traffic scheduler ran.', \Mockery::any());

        // The status file is the production-visible proof (the
        // live server runs LOG_LEVEL=warning, so the info line
        // never reaches laravel.log there).
        $this->assertTrue(Storage::disk('local')->exists('traffic-scheduler-last-run.json'));
        $status = json_decode(Storage::disk('local')->get('traffic-scheduler-last-run.json'), true);
        $this->assertNotEmpty($status['ran_at']);
        $this->assertArrayHasKey('schedule', $status);
        $this->assertArrayHasKey('queue', $status);
    }

    public function test_middleware_runs_at_most_once_per_minute(): void
    {
        config()->set('deploy.traffic_scheduler_in_tests', true);
        Log::spy();

        $this->get('/')->assertOk();
        $this->get('/')->assertOk();

        Log::shouldHaveReceived('info')->once()->with('Traffic scheduler ran.', \Mockery::any());
    }

    public function test_middleware_skips_cron_routes(): void
    {
        config()->set('deploy.traffic_scheduler_in_tests', true);
        config()->set('deploy.cron_token', 'test-cron-token');

        $this->get('/cron/schedule/wrong-token')->assertStatus(404);

        $this->assertNull(Cache::get('traffic_scheduler_last_run'));
        $this->assertFalse(Storage::disk('local')->exists('traffic-scheduler-last-run.json'));
    }

    public function test_middleware_skips_non_get_requests(): void
    {
        config()->set('deploy.traffic_scheduler_in_tests', true);

        $this->postJson('/api/login', [])->assertStatus(422);

        $this->assertNull(Cache::get('traffic_scheduler_last_run'));
        $this->assertFalse(Storage::disk('local')->exists('traffic-scheduler-last-run.json'));
    }
}
