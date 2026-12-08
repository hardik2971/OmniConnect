<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Console\Command;

/**
 * Creates (or resets) the public demo workspace shown on the platform sign-in page.
 * Idempotent: re-running resets the password and keeps the trial open.
 */
class DemoAccount extends Command
{
    protected $signature = 'omniconnect:demo-account
        {--email=demo@omniconnect.app : Demo login email}
        {--password=Demo@12345 : Demo login password}
        {--business=OmniConnect Demo : Workspace name}';

    protected $description = 'Create or reset the public demo account';

    public function handle(AuthService $auth): int
    {
        $email = strtolower((string) $this->option('email'));
        $password = (string) $this->option('password');

        $user = User::where('email', $email)->first();
        if (! $user) {
            [$user] = $auth->register([
                'name' => 'Demo User',
                'email' => $email,
                'password' => $password,
                'business_name' => (string) $this->option('business'),
                'is_email_verified' => true,
            ]);
            $this->info("Created demo account {$email}");
        } else {
            $user->update(['password' => $password, 'is_email_verified' => true]);
            $this->info("Reset demo account {$email}");
        }

        // Keep the demo workspace usable: a long trial avoids SUBSCRIPTION_REQUIRED.
        Business::where('owner_user_id', $user->id)->update(['trial_ends_at' => now()->addYears(5)]);

        return self::SUCCESS;
    }
}
