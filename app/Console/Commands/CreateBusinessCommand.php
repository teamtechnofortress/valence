<?php

namespace App\Console\Commands;

use App\Rules\NigerianPhone;
use App\Services\BusinessProvisioner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Provisions a business and its Owner (admin) account from the CLI.
 *
 * Single-store build: there is no public sign-up, so this is the way an
 * admin/business account is created ("set up by us"). Staff are then added
 * in-app by the admin.
 */
class CreateBusinessCommand extends Command
{
    protected $signature = 'business:create
        {--business= : Business name}
        {--name= : Owner (admin) full name}
        {--email= : Owner email}
        {--password= : Owner password}
        {--phone= : Phone number (optional)}
        {--state= : State (optional)}';

    protected $description = 'Create a business and its Owner (admin) account';

    public function handle(BusinessProvisioner $provisioner): int
    {
        $data = [
            'business_name' => $this->option('business') ?: $this->ask('Business name'),
            'name' => $this->option('name') ?: $this->ask('Owner (admin) full name'),
            'email' => $this->option('email') ?: $this->ask('Owner email'),
            'password' => $this->option('password') ?: $this->secret('Owner password'),
            'phone' => $this->option('phone'),
            'state' => $this->option('state'),
        ];

        $validator = Validator::make($data, [
            'business_name' => ['required', 'string', 'max:150'],
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email:rfc', 'max:255', 'unique:users,email'],
            'password' => ['required', Password::min(config('wholesale.min_password_length'))],
            'phone' => ['nullable', new NigerianPhone],
            'state' => ['nullable', 'in:'.implode(',', config('wholesale.states'))],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $data['phone'] = NigerianPhone::normalize($data['phone'] ?? null);
        $data['email'] = strtolower($data['email']);

        $owner = $provisioner->register($data);

        $this->info('Business created.');
        $this->table(
            ['Business', 'Code', 'Owner', 'Email', 'Username'],
            [[$owner->business->name, $owner->business->code, $owner->name, $owner->email, $owner->username]],
        );

        return self::SUCCESS;
    }
}
