<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Role;
use App\Models\Store;
use App\Models\TaxRate;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;

/**
 * Creates a business with everything a brand-new account needs — and nothing more.
 * New accounts start EMPTY: no demo products, customers or sales (spec Section 1).
 */
class BusinessProvisioner
{
    public function __construct(private Settings $settings) {}

    /**
     * @param  array{business_name:string,name:string,email:string,password:string,phone?:?string,state?:?string}  $data
     */
    public function register(array $data): User
    {
        return DB::transaction(function () use ($data) {
            $business = Business::create([
                'code' => Business::generateCode(),
                'name' => $data['business_name'],
                'type' => config('wholesale.defaults.business_type'),
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'state' => $data['state'] ?? null,
                'country' => config('wholesale.defaults.country'),
            ]);

            $roles = $this->seedRoles($business);

            $store = Store::withoutGlobalScope('business')->create([
                'business_id' => $business->id, 'name' => $data['business_name'], 'type' => 'RETAIL',
                'phone' => $data['phone'] ?? null, 'email' => $data['email'],
            ]);

            $owner = User::withoutGlobalScope('business')->create([
                'business_id' => $business->id,
                'role_id' => $roles['Owner']->id,
                'name' => $data['name'],
                'username' => User::makeUsername($business->code, $data['name']),
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
                'status' => 'active',
            ]);

            // The ONE place the default VAT figure is used: as an editable starting record.
            TaxRate::withoutGlobalScope('business')->create([
                'business_id' => $business->id,
                'name' => config('wholesale.defaults.tax_name'),
                'rate' => config('wholesale.defaults.tax_rate'),
                'scope' => 'business', 'is_default' => true, 'is_active' => config('wholesale.defaults.tax_active'),
            ]);

            $this->seedDiscountLimits($business, $roles);

            ActivityLogger::log('create', 'Business', "Business {$business->name} ({$business->code}) registered", $owner, 'success', $business->id);

            return $owner;
        });
    }

    /** @return array<string, Role> keyed by role name */
    public function seedRoles(Business $business): array
    {
        $roles = [];
        foreach (config('permissions.roles') as $name => $blueprint) {
            $role = Role::withoutGlobalScope('business')->create([
                'business_id' => $business->id,
                'name' => $name,
                'description' => $blueprint['description'],
                'is_system' => true,
                'is_owner' => (bool) ($blueprint['locked'] ?? false),
            ]);
            if (empty($blueprint['locked'])) {
                $role->syncPermissions(Permissions::forBlueprint($blueprint));
            }
            $roles[$name] = $role;
        }

        return $roles;
    }

    /** Defaults until the client confirms numbers: Owner 100%, Manager 10%, everyone else 0%. */
    private function seedDiscountLimits(Business $business, array $roles): void
    {
        $limits = [];
        foreach ($roles as $name => $role) {
            $limits[$role->id] = config("permissions.discount_limit_defaults.$name", 0);
        }
        $this->settings->setRaw($business, 'discount_limits', $limits);
    }
}
