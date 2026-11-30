<?php

namespace Tests\Feature;

use App\Models\hero_sections;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Round 2 fixes.
 *
 * Fix 1 - Hero Section delete was genuinely missing: the
 * controller had create/index/update but NO destroy, and no
 * delete route existed. DELETE /api/v1/hero-section/delete/{id}
 * (auth:api + ability:admin, same guards as update) now exists;
 * after deleting the only hero, creating a new one works again.
 *
 * Fix 2 - "Add admin" Role select was cosmetic: StoreUserRequest
 * had NO role rule and UserController::create never set 'role',
 * so validated() stripped the UI's role and every new user
 * silently became a plain 'admin'. Creation now accepts
 * role: admin|super_admin (default admin); the route stays
 * super_admin-only.
 *
 * Fix 3 - Self-service profile: a plain admin cannot reach the
 * Users page (super_admin gate), so they had no way to edit
 * their own name/email/password. PUT /api/v1/profile (auth:api
 * + ability:admin, NO super_admin gate) updates ONLY the
 * authenticated user; a sent 'role' is ignored.
 */
class Round2FixesTest extends TestCase
{
    use RefreshDatabase;

    private function staffAdmin(array $overrides = []): User
    {
        return User::factory()->create(array_merge(['role' => 'admin', 'password' => 'Password123'], $overrides));
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'password' => 'Password123']);
    }

    private function asUser(User $user): void
    {
        Sanctum::actingAs($user, ['*'], 'api');
    }

    private function heroPayload(): array
    {
        return [
            'logo' => 'logo.png',
            'best_auctions' => [1, 2],
            'categories' => [1],
            'navbar_links' => ['Home', 'Auctions'],
            'contact_numbers' => ['01000000000'],
        ];
    }

    private function makeHero(): hero_sections
    {
        return hero_sections::create($this->heroPayload());
    }

    // ---- Fix 1: hero delete ----

    public function test_admin_can_delete_hero_section_and_create_a_new_one_afterwards(): void
    {
        $this->asUser($this->superAdmin());
        $hero = $this->makeHero();

        $this->deleteJson("/api/v1/hero-section/delete/{$hero->id}")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('hero_sections', ['id' => $hero->id]);

        // After delete, creating a new hero must work again.
        $this->postJson('/api/v1/hero-section/create', $this->heroPayload())
            ->assertStatus(201)
            ->assertJsonPath('success', true);
        $this->assertDatabaseCount('hero_sections', 1);
    }

    public function test_unauthenticated_hero_delete_returns_401(): void
    {
        $hero = $this->makeHero();

        $this->deleteJson("/api/v1/hero-section/delete/{$hero->id}")
            ->assertStatus(401);
        $this->assertDatabaseHas('hero_sections', ['id' => $hero->id]);
    }

    public function test_hero_delete_of_missing_id_returns_404(): void
    {
        $this->asUser($this->superAdmin());

        $this->deleteJson('/api/v1/hero-section/delete/999999')
            ->assertStatus(404);
    }

    // ---- Fix 2: role on user creation ----

    public function test_super_admin_can_create_a_super_admin_who_can_log_in(): void
    {
        $this->asUser($this->superAdmin());

        $response = $this->postJson('/api/v1/users/create', [
            'name' => 'New Owner',
            'email' => 'owner2@qa.local',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'role' => 'super_admin',
        ]);

        $response->assertStatus(201)->assertJsonPath('data.role', 'super_admin');
        $this->assertDatabaseHas('users', ['email' => 'owner2@qa.local', 'role' => 'super_admin']);

        $this->postJson('/api/login', [
            'email' => 'owner2@qa.local',
            'password' => 'Password123',
        ])->assertStatus(200)->assertJsonPath('success', true);
    }

    public function test_create_user_without_role_defaults_to_admin(): void
    {
        $this->asUser($this->superAdmin());

        $this->postJson('/api/v1/users/create', [
            'name' => 'Staff',
            'email' => 'staff2@qa.local',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ])->assertStatus(201)->assertJsonPath('data.role', 'admin');

        $this->assertDatabaseHas('users', ['email' => 'staff2@qa.local', 'role' => 'admin']);
    }

    public function test_plain_admin_calling_user_create_gets_403(): void
    {
        $this->asUser($this->staffAdmin());

        $this->postJson('/api/v1/users/create', [
            'name' => 'Sneaky',
            'email' => 'sneaky@qa.local',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'role' => 'super_admin',
        ])->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'sneaky@qa.local']);
    }

    // ---- Fix 3: self-service profile ----

    public function test_admin_updates_own_name_and_email(): void
    {
        $admin = $this->staffAdmin(['name' => 'Old Name', 'email' => 'me@qa.local']);
        $other = $this->staffAdmin(['name' => 'Other', 'email' => 'other@qa.local']);
        $this->asUser($admin);

        $this->putJson('/api/v1/profile', [
            'name' => 'New Name',
            'email' => 'newme@qa.local',
        ])->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'New Name')
            ->assertJsonPath('data.email', 'newme@qa.local');

        $this->assertDatabaseHas('users', ['id' => $admin->id, 'name' => 'New Name', 'email' => 'newme@qa.local']);
        // Only the caller's own record changed.
        $this->assertDatabaseHas('users', ['id' => $other->id, 'name' => 'Other', 'email' => 'other@qa.local']);
    }

    public function test_password_change_with_correct_current_password_and_new_password_logs_in(): void
    {
        $admin = $this->staffAdmin(['email' => 'pw@qa.local']);
        $this->asUser($admin);

        $this->putJson('/api/v1/profile', [
            'current_password' => 'Password123',
            'password' => 'NewPassword456',
            'password_confirmation' => 'NewPassword456',
        ])->assertStatus(200);

        // New password works, old password no longer does.
        $this->postJson('/api/login', [
            'email' => 'pw@qa.local',
            'password' => 'NewPassword456',
        ])->assertStatus(200);
        $this->postJson('/api/login', [
            'email' => 'pw@qa.local',
            'password' => 'Password123',
        ])->assertStatus(401);
    }

    public function test_password_change_with_wrong_current_password_returns_422_and_old_password_still_works(): void
    {
        $admin = $this->staffAdmin(['email' => 'pw2@qa.local']);
        $this->asUser($admin);

        $this->putJson('/api/v1/profile', [
            'current_password' => 'WrongPassword',
            'password' => 'NewPassword456',
            'password_confirmation' => 'NewPassword456',
        ])->assertStatus(422);

        $this->postJson('/api/login', [
            'email' => 'pw2@qa.local',
            'password' => 'Password123',
        ])->assertStatus(200);
    }

    public function test_password_change_without_current_password_returns_422(): void
    {
        $this->asUser($this->staffAdmin());

        $this->putJson('/api/v1/profile', [
            'password' => 'NewPassword456',
            'password_confirmation' => 'NewPassword456',
        ])->assertStatus(422);
    }

    public function test_sending_role_on_profile_update_does_not_change_role(): void
    {
        $admin = $this->staffAdmin(['email' => 'role@qa.local']);
        $this->asUser($admin);

        $this->putJson('/api/v1/profile', [
            'name' => 'Still Staff',
            'role' => 'super_admin',
        ])->assertStatus(200);

        $this->assertDatabaseHas('users', ['id' => $admin->id, 'role' => 'admin']);
        $this->assertEquals('admin', $admin->fresh()->role);
    }

    public function test_unauthenticated_profile_update_returns_401(): void
    {
        $this->putJson('/api/v1/profile', ['name' => 'Nobody'])
            ->assertStatus(401);
    }
}
