<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 4: the admin gate from Phase 0, as executable tests.
 *
 * - Admin list endpoints are 401 without a token.
 * - An authenticated user whose role is not 'admin' gets 403.
 * - A super admin user gets 200 on user management.
 *
 * Wave Final (super admin): listing users is OWNER-only now, so
 * the "admin gets 200" case uses a super_admin, and a staff admin
 * gets 403 on the users routes (see SuperAdminTest for the full
 * matrix). The other two cases are unchanged: the gate still
 * answers 401 without a token and 403 for a non-admin role.
 *
 * NOTE: these tests were written in Phase 4 but NEVER executed here
 * (no PHP in the working environment). Run `php artisan test` on
 * staging / in CI before trusting them.
 */
class AdminGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_endpoints_are_401_without_token(): void
    {
        $this->getJson('/api/v1/users/getAllUsers')->assertStatus(401);
        $this->getJson('/api/clients')->assertStatus(401);
        $this->getJson('/api/v1/bids')->assertStatus(401);
    }

    public function test_non_admin_user_gets_403_on_admin_endpoints(): void
    {
        $user = User::factory()->create(['role' => 'member']);

        Sanctum::actingAs($user, ['*'], 'api');

        $response = $this->getJson('/api/v1/users/getAllUsers');

        $response->assertStatus(403);
        $response->assertJsonPath('success', false);
    }

    public function test_super_admin_user_can_list_users(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);

        Sanctum::actingAs($superAdmin, ['*'], 'api');

        $response = $this->getJson('/api/v1/users/getAllUsers');

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
    }

    public function test_staff_admin_cannot_list_users(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        Sanctum::actingAs($admin, ['*'], 'api');

        $this->getJson('/api/v1/users/getAllUsers')->assertStatus(403);
    }
}
