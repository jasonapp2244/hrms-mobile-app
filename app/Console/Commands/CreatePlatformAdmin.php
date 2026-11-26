<?php

namespace App\Console\Commands;

use App\Models\PlatformAdmin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Create an account for the platform owner's panel (/platform).
 *
 * Command-line only, on purpose: there is no sign-up for this panel and no
 * screen that makes another one, because whoever holds it can suspend every
 * customer. The authenticator is enrolled on first sign-in.
 */
class CreatePlatformAdmin extends Command
{
    protected $signature = 'emp:platform-admin
                            {--name= : Full name}
                            {--email= : Sign-in email}
                            {--password= : Password (prompted for if omitted)}';

    protected $description = 'Create a platform owner account for /platform';

    public function handle(): int
    {
        $name = $this->option('name') ?: $this->ask('Name');
        $email = $this->option('email') ?: $this->ask('Email');
        $password = $this->option('password') ?: $this->secret('Password (12+ characters)');

        $validator = Validator::make(compact('name', 'email', 'password'), [
            'name'     => 'required|string|max:255',
            'email'    => 'required|email|max:255|unique:platform_admins,email',
            'password' => 'required|string|min:12',
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error('  ' . $message);
            }

            return self::FAILURE;
        }

        PlatformAdmin::create(compact('name', 'email', 'password'));

        $this->info("  Created. Sign in at " . url('/platform/login') . " — you will set up an authenticator on first sign-in.");

        return self::SUCCESS;
    }
}
