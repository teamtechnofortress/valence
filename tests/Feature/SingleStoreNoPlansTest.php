<?php

namespace Tests\Feature;

use App\Models\Store;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Client decision: no plans / limits, and one store per business. */
class SingleStoreNoPlansTest extends TestCase
{
    public function test_there_are_no_plan_or_multi_store_routes_tables_or_menus(): void
    {
        foreach (Route::getRoutes() as $r) {
            $this->assertDoesNotMatchRegularExpression('#^(stores|select-store|subscription)#', $r->uri());
        }
        $this->assertFalse(Schema::hasTable('plans'));
        $this->assertFalse(Schema::hasTable('store_user'));
        $html = $this->signedIn($this->registerBusiness())->get('/dashboard')->assertOk()->getContent();
        foreach (['Subscription', 'Upgrade', 'FREE', 'Select Store', 'CURRENT STORE'] as $w) {
            $this->assertStringNotContainsString($w, $html);
        }
    }

    public function test_login_goes_straight_to_the_dashboard_with_the_one_store(): void
    {
        $owner = $this->registerBusiness(['business_name' => 'Ikeja Drinks']);
        $this->post('/login', ['identifier' => $owner->email, 'password' => self::PASSWORD])->assertRedirect('/');
        $this->get('/')->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk()->assertSee('Ikeja Drinks');
        $this->assertSame(1, Store::withoutGlobalScope('business')->where('business_id', $owner->business_id)->count());
    }

    public function test_team_has_no_user_cap(): void
    {
        $owner = $this->registerBusiness();
        $role = $this->role($owner, 'Accountant');
        for ($i = 1; $i <= 5; $i++) {
            $this->signedIn($owner)->post('/users', ['name' => "Cashier $i", 'email' => "c$i@example.test", 'password' => 'password123', 'status' => 'active', 'role_id' => $role->id])
                ->assertRedirect('/users');
        }
        $this->assertSame(6, \App\Models\User::count());
    }

    public function test_the_single_store_is_edited_from_business_details(): void
    {
        $owner = $this->registerBusiness();
        $this->signedIn($owner)->put('/settings/business', ['name' => 'Hub', 'type' => 'Wholesale', 'store_name' => 'Hub Main Shop',
            'store_address' => '5 Marina, Lagos', 'store_phone' => '0803 123 4567'])->assertSessionHas('success');
        $s = $owner->store()->fresh();
        $this->assertSame(['Hub Main Shop', '5 Marina, Lagos', '+2348031234567'], [$s->name, $s->address, $s->phone]);
    }
}
