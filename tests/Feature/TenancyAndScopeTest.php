<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TenancyAndScopeTest extends TestCase
{
    public function test_one_business_cannot_read_or_change_anothers_roles_users_(): void
    {
        $a = $this->registerBusiness();
        $b = $this->registerBusiness();
        $bRole = $this->role($b, 'Accountant');
        $bMember = $this->addMember($b, 'Staff');

        $o = $this->signedIn($a);
        $o->get("/roles/{$bRole->id}")->assertNotFound();
        $o->get("/roles/{$bRole->id}/edit")->assertNotFound();
        $o->put("/roles/{$bRole->id}", ['permissions' => ['sales.refund']])->assertNotFound();
        $o->delete("/roles/{$bRole->id}")->assertNotFound();
        $o->get("/users/{$bMember->id}/edit")->assertNotFound();
        $o->put("/users/{$bMember->id}", ['name' => 'Hacked', 'email' => 'h@h.test', 'status' => 'active', 'role_id' => $bRole->id])->assertNotFound();
        $o->delete("/users/{$bMember->id}")->assertNotFound();

        $this->assertNotSame('Hacked', $bMember->fresh()->name);
        $this->assertSame(12, $this->role($b, 'Accountant')->permissionCount(), 'B\'s role untouched');
        $this->assertSame(1, Store::withoutGlobalScope('business')->where('business_id', $b->business_id)->count(), 'B\'s store not deleted');
    }

    public function test_lists_only_show_the_signed_in_businesss_rows(): void
    {
        $a = $this->registerBusiness(['business_name' => 'Alpha Drinks']);
        $b = $this->registerBusiness(['business_name' => 'Beta Drinks']);
        $this->addMember($b, 'Accountant', ['name' => 'Beta Cashier']);

        $o = $this->signedIn($a);
        $o->get('/users')->assertOk()->assertSee($a->name)->assertDontSee('Beta Cashier');
        $this->assertSame('Alpha Drinks', $a->store()->name);
        $this->assertSame('Beta Drinks', $b->store()->name);
        $this->assertSame(5, substr_count($o->get('/roles')->getContent(), 'permissions ·'), 'exactly my 5 roles are listed');
    }

    public function test_role_names_may_repeat_across_businesses_but_not_within_one(): void
    {
        $a = $this->registerBusiness();
        $b = $this->registerBusiness();
        $this->assertSame(2, Role::withoutGlobalScope('business')->where('name', 'Accountant')->count());
        $this->signedIn($a)->post('/roles', ['name' => 'Accountant', 'permissions' => []])->assertSessionHasErrors('name');
    }

    public function test_excluded_modules_have_no_routes_menus_or_permissions(): void
    {
        $banned = '#(^|/)(ai|ai-assistant|assistant|messages|chat|online-shop|online-orders|marketplace|shop|price-checker|price-check|pc|restaurant|hotel|pharmacy|prescriptions|tax-report|reports/tax)(/|$)#i';
        foreach (Route::getRoutes() as $route) {
            $this->assertDoesNotMatchRegularExpression($banned, $route->uri(), 'excluded route exists: '.$route->uri());
        }
        $owner = $this->registerBusiness();
        $html = $this->signedIn($owner)->get('/dashboard')->getContent();
        foreach (['AI Assistant', 'Ask AI', 'Messages', 'Team Chat', 'Online Shop', 'Online Store', 'Price Checker', 'Restaurant', 'Hotel', 'Pharmacy', 'Tax Report'] as $word) {
            $this->assertStringNotContainsString($word, $html, "excluded item '$word' present in the shell");
        }
        $labels = collect(config('navigation'))->flatMap(fn ($s) => collect($s['items'])->pluck('label'))->implode('|');
        $this->assertDoesNotMatchRegularExpression('/AI|Chat|Online|Price Check|Restaurant|Hotel|Pharmac|Tax Report/i', $labels);
    }

    public function test_every_sidebar_route_exists_and_is_permission_gated_by_a_real_permission(): void
    {
        foreach (config('navigation') as $section) {
            foreach ($section['items'] as $item) {
                $this->assertTrue(Route::has($item['route']), "{$item['route']} not registered");
                if ($item['permission']) {
                    $this->assertTrue(Permissions::exists($item['permission']), "{$item['permission']} is not in the matrix");
                    $mw = Route::getRoutes()->getByName($item['route'])->gatherMiddleware();
                    $this->assertContains('permission:'.$item['permission'], $mw, "{$item['route']} not gated on the server");
                }
            }
        }
    }

    public function test_guests_cannot_reach_any_authenticated_route(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods()) || str_contains($route->uri(), '{') || str_starts_with($route->uri(), 'login') || str_starts_with($route->uri(), 'register')
                || str_starts_with($route->uri(), 'forgot') || str_starts_with($route->uri(), 'up') || str_starts_with($route->uri(), 'storage')) {
                continue;
            }
            // The app's routes answer "sign in" rather than redirecting to a web page.
            if (str_starts_with($route->uri(), 'api/')) {
                $this->getJson('/'.$route->uri())->assertUnauthorized();

                continue;
            }
            $this->get('/'.ltrim($route->uri(), '/'))->assertRedirect('/login');
        }
    }

    public function test_dashboard_banner_prompts_profile_completion_until_filled(): void
    {
        $owner = $this->registerBusiness();
        $this->signedIn($owner)->get('/dashboard')->assertSee('Complete your business profile');
        $owner->business->update(['street' => '1 Marina', 'city' => 'Lagos Island', 'state' => 'Lagos']);
        $this->signedIn($owner->fresh())->get('/dashboard')->assertDontSee('Complete your business profile');
    }
}
