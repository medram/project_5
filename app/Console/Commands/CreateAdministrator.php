<?php

namespace App\Console\Commands;

use App\Concerns\PasswordValidationRules;
use App\Enums\PlatformRoleCode;
use App\Models\PlatformRole;
use App\Models\User;
use App\Services\Platform\PlatformRoleAssignments;
use App\Services\Settings\PlatformSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CreateAdministrator extends Command
{
    use PasswordValidationRules;

    protected $signature = 'linkpilot:create-admin
        {--name= : Administrator display name}
        {--email= : Administrator email address}
        {--password= : Administrator password; omit to be prompted}';

    protected $description = 'Create the first verified super administrator for a command-line installation';

    public function handle(): int
    {
        $nameOption = $this->option('name');
        $emailOption = $this->option('email');
        $passwordOption = $this->option('password');
        $name = trim(is_string($nameOption) ? $nameOption : '');
        $email = trim(is_string($emailOption) ? $emailOption : '');
        $password = is_string($passwordOption) && $passwordOption !== ''
            ? $passwordOption
            : (string) $this->secret('Administrator password');
        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => $this->passwordRules(),
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->components->error($message);
            }

            return self::FAILURE;
        }

        DB::transaction(function () use ($name, $email, $password): void {
            $user = User::query()->create(['name' => $name, 'email' => $email, 'password' => $password]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $role = PlatformRole::query()->where('code', PlatformRoleCode::SuperAdmin->value)->firstOrFail();
            app(PlatformRoleAssignments::class)->grantSystem($user, $role);
            app(PlatformSettings::class)->importSection('general', ['site_name' => (string) config('app.name')]);
        });

        $this->components->info("Created super administrator {$email}.");

        return self::SUCCESS;
    }
}
