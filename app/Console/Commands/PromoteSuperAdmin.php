<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Wave Final (super admin): promote a user to super admin.
 *
 * Usage: php artisan user:promote owner@email
 *
 * Finds the user by email, sets role to 'super_admin' and prints
 * a confirmation. Exits non-zero when no user has that email.
 *
 * Why a command, not an endpoint: when the two-role model ships,
 * EVERY existing user is a staff admin (the users.role default
 * is 'admin') - so there is no super admin yet to promote anyone
 * through the API. The owner promotes their own account once on
 * staging with this command, and from then on super admins can
 * promote others through PUT /v1/users/update/{id} (role field).
 *
 * Registration: Laravel 12 auto-discovers commands in
 * app/Console/Commands - no registration call is needed (this
 * app has no withCommands() override in bootstrap/app.php and
 * no app/Console/Kernel.php anymore since Phase 4).
 */
class PromoteSuperAdmin extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'user:promote {email}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Promote a user to super admin by email.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $email = $this->argument('email');

        $user = User::where('email', $email)->first();

        if (! $user) {
            $this->error("No user found with email {$email}.");

            return self::FAILURE;
        }

        if ($user->isSuperAdmin()) {
            $this->info("{$email} is already a super admin.");

            return self::SUCCESS;
        }

        $user->role = 'super_admin';
        $user->save();

        $this->info("{$email} is now a super admin.");

        return self::SUCCESS;
    }
}
