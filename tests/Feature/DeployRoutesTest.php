<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * InfinityFree deploy: the one-time installer and the cron entry
 * points.
 *
 * - The installer runs migrate + storage:link + owner creation
 *   over HTTPS (shared hosting has no SSH) and disables itself
 *   after one successful run via the storage/app/installed
 *   marker. config:cache / route:cache are skipped while running
 *   unit tests (InstallController gates them on
 *   runningUnitTests()) — caching config mid-suite would poison
 *   every later test in the same phpunit process.
 * - The marker is written to the REAL local disk in tests (not
 *   faked), so setUp/tearDown remove it: a leaked marker would
 *   make every later installer test 404.
 */
class DeployRoutesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::disk('local')->delete('installed');
        config()->set('deploy.install_token', 'test-install-token');
        config()->set('deploy.cron_token', 'test-cron-token');
        config()->set('deploy.owner_name', 'Owner');
        config()->set('deploy.owner_email', 'owner@test.local');
        config()->set('deploy.owner_password', 'Password123');
    }

    protected function tearDown(): void
    {
        Storage::disk('local')->delete('installed');

        parent::tearDown();
    }

    public function test_install_wrong_token_returns_404(): void
    {
        $this->postJson('/install/wrong-token')->assertStatus(404);
        $this->assertFalse(Storage::disk('local')->exists('installed'));
        $this->assertDatabaseMissing('users', ['email' => 'owner@test.local']);
    }

    public function test_install_without_token_configured_returns_404(): void
    {
        config()->set('deploy.install_token', '');

        $this->postJson('/install/test-install-token')->assertStatus(404);
        $this->assertFalse(Storage::disk('local')->exists('installed'));
    }

    public function test_install_happy_path_creates_super_admin_and_disables_itself(): void
    {
        $response = $this->postJson('/install/test-install-token');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.owner', 'owner@test.local')
            ->assertJsonPath('data.role', 'super_admin');

        $owner = User::where('email', 'owner@test.local')->first();
        $this->assertNotNull($owner);
        $this->assertTrue($owner->isSuperAdmin());
        $this->assertTrue(Storage::disk('local')->exists('installed'));

        // Second run — even with the right token — is gone.
        $this->postJson('/install/test-install-token')->assertStatus(404);
    }

    public function test_install_missing_owner_data_returns_422_and_stays_enabled(): void
    {
        config()->set('deploy.owner_password', 'short');

        $this->postJson('/install/test-install-token')
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertFalse(Storage::disk('local')->exists('installed'));

        // Retry works after fixing the env data.
        config()->set('deploy.owner_password', 'Password123');

        $this->postJson('/install/test-install-token')->assertStatus(200);
        $this->assertTrue(User::where('email', 'owner@test.local')->exists());
    }

    public function test_cron_wrong_token_returns_404(): void
    {
        $this->getJson('/cron/schedule/wrong-token')->assertStatus(404);
        $this->getJson('/cron/queue/wrong-token')->assertStatus(404);
    }

    public function test_cron_without_token_configured_returns_404(): void
    {
        config()->set('deploy.cron_token', '');

        $this->getJson('/cron/schedule/test-cron-token')->assertStatus(404);
    }

    public function test_cron_schedule_runs_with_valid_token(): void
    {
        $this->getJson('/cron/schedule/test-cron-token')
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    }

    public function test_cron_queue_drains_with_valid_token(): void
    {
        config()->set('queue.default', 'database');

        $this->getJson('/cron/queue/test-cron-token')
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    }
}
