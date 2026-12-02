<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Makes an account a platform admin (or removes it with --revoke).
 *
 *   php artisan admin:grant you@example.com
 *
 * This is the only way to become an admin: the flag is not fillable and no endpoint
 * changes it. Running a command on the server already needs server access, which is the
 * real line between "runs the platform" and "uses the platform".
 */
final class GrantAdmin extends Command
{
    protected $signature = 'admin:grant {email : An existing account} {--revoke : Remove admin rights instead}';

    protected $description = 'Give (or remove) platform admin rights to an account';

    public function handle(): int
    {
        $user = User::query()->where('email', strtolower((string) $this->argument('email')))->first();
        if ($user === null) {
            $this->error('No account with this email. The person must sign up first.');

            return self::FAILURE;
        }

        $admin = ! $this->option('revoke');
        // forceFill: is_admin is not fillable on purpose (see User)
        $user->forceFill(['is_admin' => $admin])->save();
        $this->info($admin ? "{$user->email} is now a platform admin." : "{$user->email} is no longer a platform admin.");

        return self::SUCCESS;
    }
}
