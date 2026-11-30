<?php

namespace Tests\Feature;

use App\Mail\SendOtpMail;
use App\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Phase 4: the OTP flow fixed in Phase 0, as executable tests.
 *
 * - Register creates an UNVERIFIED client and queues the OTP mail.
 * - A wrong OTP is rejected (400) and counts as a failed attempt.
 * - An expired OTP is rejected (400) even when the code is right.
 * - Resend is throttled (5/min): the 6th request in a minute is 429.
 *
 * NOTE: these tests were written in Phase 4 but NEVER executed here
 * (no PHP in the working environment). Run `php artisan test` on
 * staging / in CI before trusting them.
 */
class OtpTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_creates_unverified_client_and_sends_otp(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/site/register', [
            'name' => 'New Client',
            'email' => 'newclient@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('success', true);

        $this->assertDatabaseHas('clients', [
            'email' => 'newclient@example.com',
            'is_verified' => 0,
        ]);

        // Test fix: SendOtpMail implements ShouldQueue (Wave 4 queue work),
        // so it is queued, not sent synchronously. assertSent() can never
        // pass here; assertQueued() is the correct expectation.
        Mail::assertQueued(SendOtpMail::class, function ($mail) {
            return $mail->hasTo('newclient@example.com');
        });
    }

    public function test_verify_with_wrong_otp_is_rejected(): void
    {
        $client = Client::factory()->unverified()->create([
            'email' => 'client@example.com',
        ]);

        $response = $this->postJson('/api/site/verify-otp', [
            'email' => 'client@example.com',
            'otp' => 999999,
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('message', 'Invalid OTP');
        $this->assertEquals(1, $client->fresh()->otp_attempts);
        $this->assertFalse((bool) $client->fresh()->is_verified);
    }

    public function test_verify_after_expiry_is_rejected_even_with_correct_otp(): void
    {
        $client = Client::factory()->unverified()->create([
            'email' => 'client@example.com',
            'otp_expires_at' => now()->subMinute(),
        ]);

        $response = $this->postJson('/api/site/verify-otp', [
            'email' => 'client@example.com',
            'otp' => 123456,
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('message', 'OTP has expired. Please request a new code.');
        $this->assertFalse((bool) $client->fresh()->is_verified);
    }

    public function test_verify_with_correct_otp_verifies_and_returns_token(): void
    {
        Client::factory()->unverified()->create([
            'email' => 'client@example.com',
        ]);

        $response = $this->postJson('/api/site/verify-otp', [
            'email' => 'client@example.com',
            'otp' => 123456,
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonStructure(['data' => ['user', 'token']]);
        $this->assertTrue((bool) Client::where('email', 'client@example.com')->first()->is_verified);
    }

    public function test_resend_otp_is_throttled(): void
    {
        Mail::fake();

        Client::factory()->unverified()->create([
            'email' => 'client@example.com',
        ]);

        // High fixes (H11): the first resend works, but an
        // immediate second one hits the 60-second per-email
        // cooldown (429) - the old 5/min IP throttle alone let an
        // attacker invalidate the victim's live code on every
        // request. After the cooldown passes, resending works
        // again (time travel, no real waiting).
        $this->postJson('/api/site/resend-otp', [
            'email' => 'client@example.com',
        ])->assertStatus(200);

        $this->postJson('/api/site/resend-otp', [
            'email' => 'client@example.com',
        ])->assertStatus(429);

        $this->travel(61)->seconds();

        $this->postJson('/api/site/resend-otp', [
            'email' => 'client@example.com',
        ])->assertStatus(200);
    }
}
