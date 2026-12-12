<?php

namespace App\Console\Commands;

use App\Domain\User\Models\User;
use Illuminate\Console\Command;

class ResetAppAuthentication extends Command
{
    protected $signature = 'app:reset-authentication {email : Email address of the account to reset}';

    protected $description = 'Reset app-based two-factor authentication for a user';

    public function handle(): int
    {
        $email = $this->argument('email');
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("No user found with email {$email}.");

            return self::FAILURE;
        }

        if (! $this->confirm("Reset app-based two-factor authentication for {$email}?")) {
            $this->info('Reset cancelled.');

            return self::SUCCESS;
        }

        User::query()->whereKey($user->getKey())->update([
            'app_authentication_secret' => null,
            'app_authentication_recovery_codes' => null,
        ]);

        $this->info("Two-factor authentication reset for {$email}. The user must set it up again at the next login.");

        return self::SUCCESS;
    }
}
