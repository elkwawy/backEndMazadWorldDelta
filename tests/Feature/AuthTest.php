<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Phase 4: the admin-auth rules from Phase 2, as executable tests.
 *
 * - Wrong password and unknown email return the SAME single 401
 *   'Invalid credentials' (no user enumeration).
 * - A successful login returns the Phase 3 envelope with
 *   data.user and data.token.
 *
 * NOTE: these tests were written in Phase 4 but NEVER executed here
 * (no PHP in the working environment). Run `php artisan test` on
 * staging / in CI before trusting them.
 */
class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_with_wrong_password_returns_single_401(): void
    {
        User::factory()->create([
            'email' => 'admin@example.com',
            'password' => Hash::make('correct-password'),
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'admin@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertStatus(401);
        $response->assertJsonPath('success', false);
        $response->assertJsonPath('message', 'Invalid credentials');
    }

    public function test_login_with_unknown_email_returns_same_401(): void
    {
        $response = $this->postJson('/api/login', [
            'email' => 'nobody@example.com',
            'password' => 'whatever',
        ]);

        $response->assertStatus(401);
        $response->assertJsonPath('success', false);
        $response->assertJsonPath('message', 'Invalid credentials');
    }

    public function test_successful_login_returns_envelope_with_token(): void
    {
        User::factory()->create([
            'email' => 'admin@example.com',
            'password' => Hash::make('correct-password'),
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'admin@example.com',
            'password' => 'correct-password',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.user.email', 'admin@example.com');
        $response->assertJsonStructure(['data' => ['user', 'token']]);
        $this->assertNotEmpty($response->json('data.token'));
    }
}
