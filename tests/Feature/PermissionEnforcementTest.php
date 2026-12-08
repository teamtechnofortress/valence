<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\User;
use App\Support\Permissions;
use Tests\TestCase;

/** Section 4: the matrix, the 5 seeded roles, and server-side (not just hidden-menu) enforcement. */
class PermissionEnforcementTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->registerBusiness();
    }

    public function test_matrix_has_every_group_named_in_section_4_and_no_excluded_modules(): void
    {
        $groups = array_keys(Permissions::groups());
        foreach (['brands', 'categories', 'credits', 'customers', 'dashboard', 'sales', 'settings',
                  'products', 'purchases', 'purchase_orders', 'suppliers', 'expenses', 'reports', 'team', 'invoices', 'registers',
                  'crates', 'deliveries', 'stock_adjustments', 'returns'] as $g) {
            $this->assertContains($g, $groups, "missing permission group $g");
        }
        foreach (['ai', 'ai_assistant', 'online_store', 'online_shop', 'restaurant', 'hotel', 'pharmacy', 'price_checker', 'messages', 'chat', 'tax_report'] as $g) {
            $this->assertNotContains($g, $groups);
        }
        foreach (['create' => 'Create Sale', 'complete' => 'Complete Sale', 'view' => 'View Sales', 'view_overview' => 'View Sales Overview', 'edit' => 'Edit Sales',
                  'delete' => 'Delete Sales', 'refund' => 'Process Refunds', 'alter_price' => 'Alter Selling Price', 'backdate' => 'Back-date Sales'] as $a => $label) {
            $this->assertSame($label, Permissions::groups()['sales']['permissions'][$a]);
        }
        $this->assertTrue(Permissions::exists('stock_adjustments.approve'));
        $this->assertTrue(Permissions::exists('customers.pay_credit'));
        $this->assertTrue(Permissions::exists('credits.manage_payments'));
        $this->assertTrue(Permissions::exists('dashboard.view_all_team'));
    }

    public function test_five_roles_are_seeded_with_the_observed_permission_counts(): void
    {
        $this->assertTrue($this->role($this->owner, 'Owner')->is_owner);
        $this->assertSame(count(Permissions::all()), $this->role($this->owner, 'Owner')->permissionCount());
        $this->assertSame(12, $this->role($this->owner, 'Accountant')->permissionCount());
        $this->assertSame(23, $this->role($this->owner, 'Store Keeper')->permissionCount());
        $this->assertSame(8, $this->role($this->owner, 'Staff')->permissionCount());
        $manager = $this->role($this->owner, 'Manager');
        $this->assertGreaterThan(40, $manager->permissionCount());
        $this->assertLessThan(count(Permissions::all()), $manager->permissionCount());
    }

    public function test_sensitive_permissions_cashier_vs_manager_vs_owner(): void
    {
        $cashier = $this->addMember($this->owner, 'Accountant');
        $manager = $this->addMember($this->owner, 'Manager');

        foreach (['sales.alter_price', 'sales.backdate', 'sales.refund', 'sales.delete'] as $p) {
            $this->assertFalse($cashier->hasPermission($p), "Cashier must not have $p");
            $this->assertFalse($cashier->can($p));
        }
        foreach (['sales.create', 'sales.complete', 'sales.view'] as $p) {
            $this->assertTrue($cashier->hasPermission($p));
        }
        // Manager can alter the selling price (Section 23), refund, back-date; cannot touch ownership actions
        foreach (['sales.alter_price', 'sales.refund', 'sales.backdate', 'stock_adjustments.approve'] as $p) {
            $this->assertTrue($manager->hasPermission($p), "Manager should have $p");
        }
        foreach (['settings.edit', 'roles.edit', 'roles.create', 'team.delete'] as $p) {
            $this->assertFalse($manager->hasPermission($p), "Manager must not have $p");
        }
        $this->assertTrue($this->owner->hasPermission('sales.alter_price'));
        $this->assertTrue($this->owner->can('anything.at_all')); // owner cannot be restricted
    }

    public function test_owner_and_cashier_can_sign_in_and_their_permissions_visibly_differ(): void
    {
        $cashier = $this->addMember($this->owner, 'Accountant');
        $adminLinks = [route('roles.index'), route('users.index'), route('settings.index')];

        // Owner: full sidebar
        $this->post('/login', ['identifier' => $this->owner->email, 'password' => self::PASSWORD]);
        $html = $this->get('/dashboard')->assertOk()->assertSee('Owner')->getContent();
        foreach ($adminLinks as $l) {
            $this->assertStringContainsString('href="'.$l.'"', $html, "Owner should see $l");
        }
        $this->post('/logout');

        // Cashier: sells, but no admin menus
        $this->post('/login', ['identifier' => $cashier->email, 'password' => self::PASSWORD])->assertRedirect('/');
        $html = $this->get('/dashboard')->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('sales.create').'"', $html);
        foreach ($adminLinks as $l) {
            $this->assertStringNotContainsString('href="'.$l.'"', $html, "Cashier must not see $l");
        }
    }

    public function test_server_rejects_what_the_menu_hides_even_when_urls_are_typed_directly(): void
    {
        $cashier = $this->addMember($this->owner, 'Accountant');
        $c = $this->signedIn($cashier);

        foreach (['/roles', '/roles/create', '/users', '/users/create', '/settings', '/settings/tax',
                  '/purchases', '/reports', '/logs', '/expenses'] as $url) {
            $c->get($url)->assertForbidden();
        }
        $roleCountBefore = Role::count();
        $c->post('/roles', ['name' => 'Backdoor', 'permissions' => ['sales.refund']])->assertForbidden();
        $c->post('/users', ['name' => 'X', 'email' => 'x@x.test', 'password' => 'password123', 'role_id' => 1, 'status' => 'active'])->assertForbidden();
        $c->put('/settings/preferences', ['low_stock_threshold' => 1])->assertForbidden();
        $c->put('/settings/discount_limits', ['limits' => [$this->role($this->owner, 'Accountant')->id => 100]])->assertForbidden();
        $c->put('/roles/'.$this->role($this->owner, 'Accountant')->id, ['permissions' => ['sales.alter_price']])->assertForbidden();
        $c->delete('/roles/'.$this->role($this->owner, 'Staff')->id)->assertForbidden();
        $c->delete('/users/'.$this->owner->id)->assertForbidden();

        $this->assertSame($roleCountBefore, Role::count());
        $this->assertFalse($cashier->fresh()->hasPermission('sales.alter_price'));
        // ...while what a cashier is entitled to works
        foreach (['/dashboard', '/sales/create', '/sales', '/registers', '/my-account'] as $url) {
            $c->get($url)->assertOk();
        }
    }

    public function test_owner_reaches_every_module(): void
    {
        $o = $this->signedIn($this->owner);
        foreach (['/dashboard', '/roles', '/roles/create', '/users', '/users/create', '/settings/business', '/sales/create', '/reports', '/my-account'] as $url) {
            $o->get($url)->assertStatus(200);
        }
    }

    public function test_view_only_permission_cannot_write(): void
    {
        $manager = $this->addMember($this->owner, 'Manager'); // roles.view yes, roles.edit no, settings.view yes, settings.edit no
        $m = $this->signedIn($manager);
        $m->get('/roles')->assertOk();
        $m->get('/settings/preferences')->assertOk()->assertSee('can view these settings');
        $m->put('/settings/preferences', ['low_stock_threshold' => 3])->assertForbidden();
        $m->get('/roles/'.$this->role($this->owner, 'Staff')->id.'/edit')->assertForbidden();
    }

    public function test_editing_a_role_takes_effect_immediately_and_is_logged(): void
    {
        $cashier = $this->addMember($this->owner, 'Accountant');
        $role = $this->role($this->owner, 'Accountant');
        $this->signedIn($cashier)->get('/sales/create')->assertOk();

        $keep = array_values(array_diff($role->permissionKeys(), ['sales.create']));
        $this->signedIn($this->owner)->put("/roles/{$role->id}", ['description' => $role->description, 'permissions' => $keep])->assertRedirect('/roles');

        $this->signedIn($cashier->fresh())->get('/sales/create')->assertForbidden();
        $log = ActivityLog::withoutGlobalScope('business')->where('module', 'Roles')->where('action', 'update')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('sales.create', $log->description);
        $this->assertSame($this->owner->id, $log->user_id);
    }

    public function test_create_role_screen_saves_a_custom_role_with_grouped_permissions(): void
    {
        $this->signedIn($this->owner)->post('/roles', [
            'name' => 'Store Supervisor', 'description' => 'Runs the floor',
            'permissions' => ['sales.create', 'sales.view', 'products.view', 'bogus.permission'],
        ])->assertSessionHasErrors('permissions.3');   // unknown keys are rejected, not silently stored

        $this->signedIn($this->owner)->post('/roles', [
            'name' => 'Store Supervisor', 'description' => 'Runs the floor', 'permissions' => ['sales.create', 'sales.view', 'products.view'],
        ])->assertRedirect('/roles');
        $role = $this->role($this->owner, 'Store Supervisor');
        $this->assertFalse($role->is_system);
        $this->assertSame(3, $role->permissionCount());
        $this->signedIn($this->owner)->get('/roles')->assertSee('Store Supervisor')->assertSee('3</b> permissions', false);
        $this->signedIn($this->owner)->post('/roles', ['name' => 'Store Supervisor', 'permissions' => []])->assertSessionHasErrors('name'); // unique per business
    }

    public function test_role_screen_shows_all_permission_groups_select_all_and_member_counts(): void
    {
        $this->addMember($this->owner, 'Accountant');
        $this->addMember($this->owner, 'Accountant');
        $html = $this->signedIn($this->owner)->get('/roles/create')->assertOk()->assertSee('Select All')->assertSee('Role Name')->getContent();
        foreach (['Credit Sales', 'Alter Selling Price', 'Back-date Sales', 'Process Refunds', 'Approve Stock Adjustment', 'Pay Customer Credit'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringNotContainsString('View Brands', $html);
        $this->assertStringNotContainsString('View Services', $html);
        $this->signedIn($this->owner)->get('/roles')->assertOk()->assertSee('2</b> members', false);
    }

    public function test_owner_role_is_locked_and_system_roles_cannot_be_deleted(): void
    {
        $o = $this->signedIn($this->owner);
        $ownerRole = $this->role($this->owner, 'Owner');
        $o->put("/roles/{$ownerRole->id}", ['permissions' => ['sales.view']])->assertForbidden();
        $o->get("/roles/{$ownerRole->id}/edit")->assertRedirect("/roles/{$ownerRole->id}");
        $o->delete("/roles/{$ownerRole->id}")->assertSessionHasErrors('role');
        $o->delete('/roles/'.$this->role($this->owner, 'Accountant')->id)->assertSessionHasErrors('role');
        $this->assertTrue($this->owner->fresh()->hasPermission('settings.edit'));
    }

    public function test_cannot_delete_a_role_that_still_has_members_but_can_delete_an_unused_custom_role(): void
    {
        $o = $this->signedIn($this->owner);
        $o->post('/roles', ['name' => 'Temp Role', 'permissions' => ['sales.view']]);
        $temp = $this->role($this->owner, 'Temp Role');
        $this->addMember($this->owner, 'Temp Role');
        $o->delete("/roles/{$temp->id}")->assertSessionHasErrors('role');
        User::withoutGlobalScope('business')->where('role_id', $temp->id)->forceDelete();
        $o->delete("/roles/{$temp->id}")->assertRedirect('/roles');
        $this->assertDatabaseMissing('roles', ['id' => $temp->id]);
    }

    public function test_privilege_escalation_is_blocked(): void
    {
        // A "Roles Admin" can edit roles but only hand out permissions they hold themselves.
        $this->signedIn($this->owner)->post('/roles', ['name' => 'Roles Admin', 'permissions' => ['roles.view', 'roles.create', 'roles.edit', 'sales.view', 'team.view', 'team.create']]);
        $admin = $this->addMember($this->owner, 'Roles Admin');
        $a = $this->signedIn($admin);

        $a->post('/roles', ['name' => 'Sneaky', 'permissions' => ['sales.view', 'sales.refund']])->assertForbidden();
        $this->assertDatabaseMissing('roles', ['name' => 'Sneaky']);
        $a->post('/roles', ['name' => 'Fine', 'permissions' => ['sales.view']])->assertRedirect('/roles');

        // ...and cannot self-promote by editing their own role
        $own = $this->role($this->owner, 'Roles Admin');
        $a->put("/roles/{$own->id}", ['name' => 'Roles Admin', 'permissions' => ['roles.view', 'roles.edit', 'sales.refund']])->assertForbidden();
        $this->assertFalse($admin->fresh()->hasPermission('sales.refund'));

        // ...nor assign a more powerful role (Manager) to a team member, nor the Owner role
                $a->post('/users', ['name' => 'New Guy', 'email' => 'newguy@example.test', 'password' => 'password123', 'status' => 'active',
            'role_id' => $this->role($this->owner, 'Manager')->id])->assertSessionHasErrors('role_id');
        $a->post('/users', ['name' => 'New Guy', 'email' => 'newguy@example.test', 'password' => 'password123', 'status' => 'active',
            'role_id' => $this->role($this->owner, 'Owner')->id])->assertSessionHasErrors('role_id');
    }

    public function test_role_edit_by_non_owner_preserves_permissions_they_cannot_see(): void
    {
        $this->signedIn($this->owner)->post('/roles', ['name' => 'Roles Admin', 'permissions' => ['roles.view', 'roles.edit', 'sales.view']]);
        $admin = $this->addMember($this->owner, 'Roles Admin');
        $staffRole = $this->role($this->owner, 'Staff');
        $before = $staffRole->permissionKeys();

        // Admin saves Staff with only what they can see/grant; permissions they don't hold must stay untouched.
        $this->signedIn($admin)->put("/roles/{$staffRole->id}", ['permissions' => ['sales.view']])->assertRedirect('/roles');
        $after = $staffRole->fresh()->permissionKeys();
        foreach (array_diff($before, ['sales.view', 'roles.view', 'roles.edit']) as $p) {
            $this->assertContains($p, $after, "$p must survive a non-owner edit");
        }
    }

    public function test_team_rules_owner_and_self_protection(): void
    {
        $o = $this->signedIn($this->owner);
        $cashier = $this->addMember($this->owner, 'Accountant');

        $o->delete("/users/{$this->owner->id}")->assertSessionHasErrors('user');
        $o->put("/users/{$this->owner->id}", ['name' => 'Owner', 'email' => $this->owner->email, 'status' => 'inactive', 'role_id' => $cashier->role_id])->assertRedirect('/users');
        $this->assertTrue($this->owner->fresh()->isOwner());
        $this->assertTrue($this->owner->fresh()->isActive());

        $o->put("/users/{$cashier->id}", ['name' => 'Renamed', 'email' => $cashier->email, 'status' => 'inactive', 'role_id' => $cashier->role_id])->assertRedirect('/users');
        $this->assertFalse($cashier->fresh()->isActive());
        $o->delete("/users/{$cashier->id}")->assertRedirect('/users');
        $this->assertSoftDeleted('users', ['id' => $cashier->id]);
    }

    public function test_team_member_creation_generates_username_validates_phone_and_logs(): void
    {
        $role = $this->role($this->owner, 'Accountant');
        $this->signedIn($this->owner)->post('/users', ['name' => 'Chidi Okafor', 'email' => 'chidi@example.test', 'phone' => '12345', 'password' => 'password123',
            'status' => 'active', 'role_id' => $role->id])->assertSessionHasErrors('phone');
        $this->signedIn($this->owner)->post('/users', ['name' => 'Chidi Okafor', 'email' => 'chidi@example.test', 'phone' => '0803 123 4567', 'password' => 'password123',
            'status' => 'active', 'role_id' => $role->id])->assertRedirect('/users');

        $u = User::where('email', 'chidi@example.test')->firstOrFail();
        $this->assertSame($this->owner->business->code.'_chidiokafor', $u->username);
        $this->assertSame('+2348031234567', $u->phone);
        // the new cashier can sign in with the generated username
        $this->post('/logout');
        $this->post('/login', ['mode' => 'username', 'identifier' => $u->username, 'password' => 'password123'])->assertRedirect('/');
        $this->assertTrue(ActivityLog::withoutGlobalScope('business')->where('module', 'Team')->where('action', 'create')->exists());
    }

    public function test_team_filters_by_role_and_status(): void
    {
        $c = $this->addMember($this->owner, 'Accountant', ['name' => 'Zed Cashier']);
        $this->addMember($this->owner, 'Staff', ['name' => 'Amy Staff', 'status' => 'inactive']);
        $o = $this->signedIn($this->owner);
        $o->get('/users?role='.$c->role_id)->assertSee('Zed Cashier')->assertDontSee('Amy Staff');
        $o->get('/users?status=inactive')->assertSee('Amy Staff')->assertDontSee('Zed Cashier');
    }
}
