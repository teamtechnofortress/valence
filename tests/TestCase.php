<?php

namespace Tests;

use App\Models\Role;
use App\Models\User;
use App\Services\BusinessProvisioner;
use App\Services\Settings;
use App\Support\Xlsx;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    public const PASSWORD = 'password123';

    protected function setUp(): void
    {
        parent::setUp();
        // Sales carry no VAT by default; the tests keep it on so the tax arithmetic stays covered.
        config(['wholesale.defaults.tax_active' => true]);
        // The client's Accountant only completes saved sales (see SavedSalesTest); other tests use them to ring up sales.
        config(['permissions.roles.Accountant.permissions' => [...config('permissions.roles.Accountant.permissions'), 'sales.create']]);
    }

    /** Register a new business (Free plan) and return its Owner. */
    protected function registerBusiness(array $over = []): User
    {
        static $n = 0;
        $n++;

        $owner = app(BusinessProvisioner::class)->register($over + [
            'business_name' => "Test Drinks $n",
            'name' => "Owner $n",
            'email' => "owner$n@example.test",
            'password' => self::PASSWORD,
            'phone' => '08031234567',
            'state' => 'Lagos',
        ]);
        // Most tests are not about expiry and leave the dates out; the ones that are turn this back on.
        app(Settings::class)->set($owner->business_id, 'require_expiry', false);

        return $owner;
    }

    /** Add a team member holding a seeded (or named) role in the owner's business. */
    protected function addMember(User $owner, string $roleName, array $over = []): User
    {
        static $m = 0;
        $m++;
        $role = Role::withoutGlobalScope('business')->where('business_id', $owner->business_id)->where('name', $roleName)->firstOrFail();

        return User::withoutGlobalScope('business')->create($over + [
            'business_id' => $owner->business_id,
            'role_id' => $role->id,
            'name' => "$roleName $m",
            'username' => User::makeUsername($owner->business->code, "$roleName $m"),
            'email' => strtolower(str_replace(' ', '', $roleName))."$m@example.test",
            'password' => self::PASSWORD,
            'status' => 'active',
        ]);
    }

    protected function role(User $owner, string $name): Role
    {
        return Role::withoutGlobalScope('business')->where('business_id', $owner->business_id)->where('name', $name)->firstOrFail();
    }

    /** Act as a user through the real session guard. */
    protected function signedIn(User $user)
    {
        return $this->actingAs($user);
    }

    /** The first sheet of a downloaded .xlsx as plain text: one line per row, cells joined by commas. */
    protected function sheetText(string $bytes): string
    {
        $file = tempnam(sys_get_temp_dir(), 'sheet');
        file_put_contents($file, $bytes);
        $rows = Xlsx::read($file);
        unlink($file);
        ksort($rows);

        return implode("\n", array_map(fn ($cells) => implode(',', $cells), $rows))."\n";
    }
}
