<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave Final (client management fix): the missing client
 * show / update / delete (admin) and the client self-service
 * profile (GET/PATCH /site/me).
 *
 * - Admin can show one client, update name / email / is_verified,
 *   and delete a client.
 * - Admin update rejects a duplicate email (422) and rejects any
 *   password or otp change (422, prohibited - never silently
 *   ignored).
 * - A client can read and rename their OWN profile, but cannot
 *   change their own email (422) - the email is the login + OTP
 *   identity and changes only through an admin.
 * - There is no way for a client to touch another client's
 *   profile: /site/me is always the token owner.
 *
 * NOTE: these tests were written in Wave Final but NEVER executed
 * here (no PHP in the working environment). Run
 * `php artisan test` on staging / in CI before trusting them.
 */
class ClientManagementTest extends TestCase
{
    use RefreshDatabase;

    private function asAdmin(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']), ['*'], 'api');
    }

    private function asClient(Client $client): void
    {
        Sanctum::actingAs($client, ['*'], 'site');
    }

    public function test_admin_can_show_update_and_delete_a_client(): void
    {
        $client = Client::factory()->create(['is_verified' => false]);

        $this->asAdmin();

        $this->getJson("/api/v1/clients/{$client->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $client->id)
            ->assertJsonPath('data.email', $client->email)
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.otp');

        $this->putJson("/api/v1/clients/{$client->id}", [
            'name' => 'Updated Name',
            'is_verified' => true,
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Updated Name')
            ->assertJsonPath('data.is_verified', true);

        $this->deleteJson("/api/v1/clients/{$client->id}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('clients', ['id' => $client->id]);

        $this->getJson("/api/v1/clients/{$client->id}")->assertStatus(404);
    }

    public function test_admin_update_rejects_duplicate_email_and_password_change(): void
    {
        $first = Client::factory()->create();
        $second = Client::factory()->create();

        $this->asAdmin();

        // Another client's email: 422.
        $this->putJson("/api/v1/clients/{$second->id}", [
            'email' => $first->email,
        ])->assertStatus(422);

        // The client's OWN email is fine (unique check ignores self).
        $this->putJson("/api/v1/clients/{$second->id}", [
            'email' => $second->email,
        ])->assertStatus(200);

        // Password / OTP can never change through this endpoint.
        $this->putJson("/api/v1/clients/{$second->id}", [
            'password' => 'new-password',
        ])->assertStatus(422);

        $this->putJson("/api/v1/clients/{$second->id}", [
            'otp' => 123456,
        ])->assertStatus(422);
    }

    public function test_admin_client_endpoints_require_admin(): void
    {
        $client = Client::factory()->create();

        $this->getJson("/api/v1/clients/{$client->id}")->assertStatus(401);

        Sanctum::actingAs(User::factory()->create(['role' => 'member']), ['*'], 'api');
        $this->getJson("/api/v1/clients/{$client->id}")->assertStatus(403);
    }

    public function test_client_can_read_and_rename_own_profile_only(): void
    {
        $me = Client::factory()->create(['name' => 'Me', 'is_verified' => true]);
        $other = Client::factory()->create(['name' => 'Other', 'is_verified' => true]);

        $this->asClient($me);

        $this->getJson('/api/site/me')
            ->assertStatus(200)
            ->assertJsonPath('data.id', $me->id)
            ->assertJsonPath('data.name', 'Me');

        $this->patchJson('/api/site/me', ['name' => 'My New Name'])
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'My New Name');

        // The other client's profile is untouched: /site/me is
        // always the token owner, there is no id to aim at.
        $this->assertSame('Other', $other->fresh()->name);
        $this->assertSame('My New Name', $me->fresh()->name);
    }

    public function test_client_cannot_change_own_email(): void
    {
        $me = Client::factory()->create(['is_verified' => true]);

        $this->asClient($me);

        $this->patchJson('/api/site/me', ['email' => 'new@example.com'])
            ->assertStatus(422);

        $this->assertSame($me->email, $me->fresh()->email);
    }

    public function test_client_profile_requires_authentication(): void
    {
        $this->getJson('/api/site/me')->assertStatus(401);
        $this->patchJson('/api/site/me', ['name' => 'X'])->assertStatus(401);
    }
}
