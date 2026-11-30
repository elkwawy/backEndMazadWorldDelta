<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave Final (super admin): the two-role model.
 *
 * - Roles: 'super_admin' (platform owners, full control) and
 *   'admin' (staff, operational). isAdmin() is true for BOTH, so
 *   every operational endpoint stays open to staff admins; only
 *   user management (v1/users/*) and platform settings
 *   (v1/settings/*) require 'super_admin'.
 * - A staff admin gets 403 on the users and settings routes; a
 *   super_admin gets 200; a staff admin still gets 200 on a
 *   regular admin route (orders).
 * - Deleting or demoting the LAST super_admin returns 409; with
 *   two super_admins, deleting one works.
 * - `php artisan user:promote {email}` promotes a user (exit 0)
 *   and fails (non-zero exit) for an unknown email.
 *
 * NOTE: these tests were written in Wave Final but NEVER executed
 * here (no PHP in the working environment). Run
 * `php artisan test` on staging / in CI before trusting them.
 */
class SuperAdminTest extends TestCase
{
    use RefreshDatabase;

    private function staffAdmin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => 'super_admin']);
    }

    private function asUser(User $user): void
    {
        Sanctum::actingAs($user, ['*'], 'api');
    }

    public function test_staff_admin_gets_403_on_users_and_settings_routes(): void
    {
        $this->asUser($this->staffAdmin());

        $this->getJson('/api/v1/users/getAllUsers')->assertStatus(403);
        $this->getJson('/api/v1/users/singleUser/1')->assertStatus(403);
        $this->postJson('/api/v1/users/create', [
            'name' => 'New',
            'email' => 'new@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertStatus(403);
        $this->getJson('/api/v1/settings')->assertStatus(403);
        $this->putJson('/api/v1/settings/commission', [
            'commission_total_percent' => 10,
            'commission_buyer_percent' => 5,
            'commission_seller_percent' => 5,
        ])->assertStatus(403);
        $this->putJson('/api/v1/settings/auto-bid-tiers', [
            'tiers' => [['max' => null, 'step' => 10]],
        ])->assertStatus(403);
    }

    public function test_super_admin_gets_200_on_users_and_settings_routes(): void
    {
        $this->asUser($this->superAdmin());

        $this->getJson('/api/v1/users/getAllUsers')->assertStatus(200);
        $this->getJson('/api/v1/settings')->assertStatus(200);
    }

    public function test_staff_admin_keeps_operational_access(): void
    {
        // The 'admin' gate covers BOTH roles: a staff admin can
        // still run the platform day-to-day (orders, sellers,
        // analytics, ...). Only users + settings moved.
        $this->asUser($this->staffAdmin());

        $this->getJson('/api/v1/orders')->assertStatus(200);
        $this->getJson('/api/v1/sellers')->assertStatus(200);
        $this->getJson('/api/v1/analytics/overview')->assertStatus(200);
        $this->getJson('/api/v1/fraud-flags')->assertStatus(200);
    }

    public function test_super_admin_also_keeps_operational_access(): void
    {
        $this->asUser($this->superAdmin());

        $this->getJson('/api/v1/orders')->assertStatus(200);
    }

    public function test_deleting_the_last_super_admin_is_409(): void
    {
        $only = $this->superAdmin();

        $this->asUser($only);

        $this->deleteJson("/api/v1/users/delete/{$only->id}")
            ->assertStatus(409);

        $this->assertDatabaseHas('users', ['id' => $only->id]);
    }

    public function test_demoting_the_last_super_admin_is_409(): void
    {
        $only = $this->superAdmin();

        $this->asUser($only);

        $this->postJson("/api/v1/users/update/{$only->id}", ['role' => 'admin'])
            ->assertStatus(409);

        $this->assertSame('super_admin', $only->fresh()->role);
    }

    public function test_deleting_one_of_two_super_admins_works(): void
    {
        $first = $this->superAdmin();
        $second = $this->superAdmin();

        $this->asUser($first);

        $this->deleteJson("/api/v1/users/delete/{$second->id}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('users', ['id' => $second->id]);

        // And now the remaining one is the last: deleting them is 409.
        $this->deleteJson("/api/v1/users/delete/{$first->id}")
            ->assertStatus(409);
    }

    public function test_role_update_validation_and_promotion_via_api(): void
    {
        $superAdmin = $this->superAdmin();
        $staff = $this->staffAdmin();

        $this->asUser($superAdmin);

        // An invalid role is rejected.
        $this->postJson("/api/v1/users/update/{$staff->id}", ['role' => 'owner'])
            ->assertStatus(422);

        // A super admin can promote a staff admin through the API.
        $this->postJson("/api/v1/users/update/{$staff->id}", ['role' => 'super_admin'])
            ->assertStatus(200)
            ->assertJsonPath('data.role', 'super_admin');

        $this->assertSame('super_admin', $staff->fresh()->role);
    }

    public function test_promote_command_promotes_a_user(): void
    {
        $user = $this->staffAdmin();

        $this->artisan('user:promote', ['email' => $user->email])
            ->assertExitCode(0);

        $this->assertSame('super_admin', $user->fresh()->role);
    }

    public function test_promote_command_fails_for_unknown_email(): void
    {
        $this->artisan('user:promote', ['email' => 'nobody@example.com'])
            ->assertFailed();
    }

    public function test_new_users_default_to_staff_admin(): void
    {
        // The users.role column default is 'admin': a user created
        // without an explicit role is a staff admin, never an owner.
        $user = User::factory()->create();

        $this->assertSame('admin', $user->role);
        $this->assertTrue($user->isAdmin());
        $this->assertFalse($user->isSuperAdmin());

        $owner = $this->superAdmin();

        $this->assertTrue($owner->isAdmin());
        $this->assertTrue($owner->isSuperAdmin());
    }
}
