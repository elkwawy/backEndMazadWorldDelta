<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

/**
 * InfinityFree deploy: one-time installer.
 *
 * Shared hosting has no SSH, so the first deploy cannot run
 * `php artisan migrate` / `storage:link` / `user:promote` by hand.
 * This route does it over HTTPS instead:
 *
 *   POST /install/{token}
 *
 * - The token must equal INSTALL_TOKEN (constant-time compare).
 *   An empty INSTALL_TOKEN disables the route entirely (404).
 * - After a successful run a marker file (storage/app/installed)
 *   is written and every later call answers 404, even with the
 *   right token. The installer can never run twice.
 * - Steps, in order: migrate --force, storage:link,
 *   config:cache, route:cache, create/promote the first
 *   super_admin owner from INSTALL_OWNER_*.
 * - config:cache / route:cache are skipped while running unit
 *   tests: caching config mid-suite would poison every later
 *   test in the same phpunit process (env overrides in
 *   phpunit.xml would be ignored).
 * - The route is excluded from CSRF in bootstrap/app.php: it is
 *   a server-to-server call from curl, and the 128-bit token in
 *   the URL is the authentication.
 */
class InstallController extends Controller
{
    public function install(string $token): JsonResponse
    {
        if ($this->alreadyInstalled()) {
            abort(404);
        }

        if (! $this->tokenValid($token)) {
            abort(404);
        }

        $steps = [];

        try {
            Artisan::call('migrate', ['--force' => true]);
            $steps['migrate'] = trim(Artisan::output()) ?: 'done';
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Migration failed.',
                'data' => ['error' => $e->getMessage()],
            ], 500);
        }

        try {
            Artisan::call('storage:link');
            $steps['storage_link'] = trim(Artisan::output()) ?: 'done';
        } catch (\Throwable $e) {
            // A failed symlink must not block the install: with
            // Cloudinary as the upload disk no local link is needed
            // at all, and the owner can link it later by hand.
            $steps['storage_link'] = 'warning: '.$e->getMessage();
        }

        if (! app()->runningUnitTests()) {
            Artisan::call('config:cache');
            $steps['config_cache'] = trim(Artisan::output()) ?: 'done';
            Artisan::call('route:cache');
            $steps['route_cache'] = trim(Artisan::output()) ?: 'done';
        } else {
            $steps['config_cache'] = 'skipped (unit tests)';
            $steps['route_cache'] = 'skipped (unit tests)';
        }

        $owner = $this->createOwner();

        if ($owner === null) {
            // The config was already cached above from the .env
            // as it stands now. Clear it again so a retry after
            // fixing INSTALL_OWNER_* in .env reads the NEW values
            // instead of the stale cache.
            if (! app()->runningUnitTests()) {
                Artisan::call('config:clear');
            }

            return response()->json([
                'success' => false,
                'message' => 'Owner not created: set INSTALL_OWNER_NAME, INSTALL_OWNER_EMAIL and INSTALL_OWNER_PASSWORD (min 8 chars) in .env, then retry.',
                'data' => ['steps' => $steps],
            ], 422);
        }

        Storage::disk('local')->put('installed', now()->toDateTimeString().' owner='.$owner->email);

        return response()->json([
            'success' => true,
            'message' => 'Installed. The installer is now disabled.',
            'data' => [
                'steps' => $steps,
                'owner' => $owner->email,
                'role' => $owner->role,
            ],
        ]);
    }

    private function alreadyInstalled(): bool
    {
        return Storage::disk('local')->exists('installed');
    }

    private function tokenValid(string $token): bool
    {
        $expected = (string) config('deploy.install_token', '');

        return $expected !== '' && hash_equals($expected, $token);
    }

    /**
     * Create the first owner (or promote the existing account
     * with that email). Returns null when the env data is
     * missing/invalid, so the install can be retried after
     * fixing .env. The plain password is hashed once by the
     * User model's 'hashed' cast — never Hash::make() it here
     * (the old double-hash bug came from exactly that).
     */
    private function createOwner(): ?User
    {
        $name = (string) config('deploy.owner_name', '');
        $email = (string) config('deploy.owner_email', '');
        $password = (string) config('deploy.owner_password', '');

        if ($name === '' || $email === '' || mb_strlen($password) < 8
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        $user = User::firstOrCreate(
            ['email' => $email],
            ['name' => $name, 'password' => $password]
        );

        if (! $user->isSuperAdmin()) {
            $user->role = 'super_admin';
            $user->save();
        }

        return $user->fresh();
    }
}
