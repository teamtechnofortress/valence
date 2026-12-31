<?php

namespace Tests\Feature;

use App\Mail\AuthorizationCodeMail;
use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AuthTest extends TestCase
{
    public function test_there_is_no_public_sign_up_page(): void
    {
        // Single-store build: only login is public; registration is removed.
        $this->get('/register')->assertNotFound();
        $this->post('/register', [])->assertNotFound();
        $this->get('/login')->assertOk()->assertDontSee('route(\'register\')');
    }

    public function test_business_create_command_provisions_an_empty_business_with_five_roles_and_one_store(): void
    {
        $this->artisan('business:create', [
            '--business' => 'Adewale Drinks', '--name' => 'Ade Wale', '--email' => 'Ade@Example.test',
            '--phone' => '0803 123 4567', '--state' => 'Lagos', '--password' => 'secret-pass',
        ])->assertSuccessful();

        $owner = User::withoutGlobalScope('business')->where('email', 'ade@example.test')->firstOrFail();
        $b = $owner->business;
        $this->assertMatchesRegularExpression('/^INK-[A-Z0-9]{8}$/', $b->code);
        $this->assertSame('NG', $b->country);
        $this->assertStringStartsWith($b->code.'_', $owner->username);
        $this->assertSame('+2348031234567', $owner->phone);
        $this->assertEqualsCanonicalizing(['Owner', 'Manager', 'Accountant', 'Store Keeper', 'Staff'], Role::withoutGlobalScope('business')->where('business_id', $b->id)->pluck('name')->all());
        $this->assertSame(1, Store::withoutGlobalScope('business')->where('business_id', $b->id)->count(), 'single-store build: exactly one store');
        $this->assertSame('Adewale Drinks', $owner->store()->name);
        $this->assertTrue($owner->isOwner());
        // starts empty: no demo catalogue data (products module ships empty)
        $this->assertDatabaseCount('products', 0);
    }

    public function test_business_create_command_validates_input(): void
    {
        $this->artisan('business:create', ['--business' => 'X', '--name' => 'Y', '--email' => 'a@b.test', '--phone' => '12345', '--password' => 'short'])
            ->assertFailed();
        $owner = $this->registerBusiness();
        $this->artisan('business:create', ['--business' => 'X', '--name' => 'Y', '--email' => $owner->email, '--password' => 'longenough1'])
            ->assertFailed();
    }

    public function test_sign_in_with_email_and_with_username(): void
    {
        $owner = $this->registerBusiness();
        $this->post('/login', ['mode' => 'email', 'identifier' => strtoupper($owner->email), 'password' => self::PASSWORD])->assertRedirect('/');
        $this->assertAuthenticatedAs($owner);
        $this->post('/logout');
        $this->assertGuest();

        $this->post('/login', ['mode' => 'username', 'identifier' => $owner->username, 'password' => self::PASSWORD])->assertRedirect('/');
        $this->assertAuthenticatedAs($owner);
    }

    public function test_signing_in_lands_on_the_dashboard_not_the_page_that_was_open_before(): void
    {
        $owner = $this->registerBusiness();
        auth()->logout();

        // Sent to the login page from the till; after signing in the way back is the Dashboard.
        $this->get('/sales/create')->assertRedirect('/login');
        $this->post('/login', ['mode' => 'email', 'identifier' => $owner->email, 'password' => self::PASSWORD])->assertRedirect('/');
        $this->get('/')->assertRedirect('/dashboard');
    }

    public function test_the_single_sign_in_box_works_out_email_or_username_by_itself(): void
    {
        $owner = $this->registerBusiness();
        $this->post('/login', ['identifier' => $owner->username, 'password' => self::PASSWORD])->assertRedirect('/');
        $this->assertAuthenticatedAs($owner);
        $this->post('/logout');
        $this->post('/login', ['identifier' => $owner->email, 'password' => self::PASSWORD])->assertRedirect('/');
        $this->assertAuthenticatedAs($owner);
    }

    public function test_wrong_password_inactive_user_and_unknown_user_cannot_sign_in(): void
    {
        $owner = $this->registerBusiness();
        $cashier = $this->addMember($owner, 'Accountant');

        $this->post('/login', ['identifier' => $owner->email, 'password' => 'nope-nope'])->assertSessionHasErrors('identifier');
        $this->post('/login', ['identifier' => 'ghost@example.test', 'password' => 'whatever1'])->assertSessionHasErrors('identifier');
        $cashier->update(['status' => 'inactive']);
        $this->post('/login', ['identifier' => $cashier->email, 'password' => self::PASSWORD])->assertSessionHasErrors('identifier');
        $this->assertGuest();
    }

    public function test_keep_me_signed_in_sets_the_remember_cookie_only_when_ticked(): void
    {
        $owner = $this->registerBusiness();
        $with = $this->post('/login', ['identifier' => $owner->email, 'password' => self::PASSWORD, 'remember' => '1']);
        $this->assertNotNull($with->getCookie(\Auth::guard()->getRecallerName() ?? 'remember_web'), 'remember cookie expected');
        $this->post('/logout');

        $without = $this->post('/login', ['identifier' => $owner->email, 'password' => self::PASSWORD]);
        $this->assertNull($without->getCookie(\Auth::guard()->getRecallerName()), 'no remember cookie expected');
    }

    public function test_repeated_failures_are_throttled(): void
    {
        $owner = $this->registerBusiness();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['identifier' => $owner->email, 'password' => 'wrong-pass'])->assertSessionHasErrors('identifier');
        }
        // even the right password is refused while throttled
        $this->post('/login', ['identifier' => $owner->email, 'password' => self::PASSWORD])
            ->assertSessionHasErrors('identifier');
        $this->assertGuest();
        $this->assertStringContainsString('Too many', session('errors')->first('identifier'));
    }

    public function test_password_recovery_end_to_end(): void
    {
        Notification::fake();
        $owner = $this->registerBusiness();

        $this->post('/forgot-password', ['email' => $owner->email])->assertSessionHas('status');
        $token = null;
        Notification::assertSentTo($owner, ResetPassword::class, function ($n) use (&$token) {
            $token = $n->token;

            return true;
        });

        $this->get("/reset-password/$token?email=".urlencode($owner->email))->assertOk()->assertSee('Choose a new password');
        $this->post('/reset-password', ['token' => 'bad-token', 'email' => $owner->email, 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'])
            ->assertSessionHasErrors('email');
        $this->post('/reset-password', ['token' => $token, 'email' => $owner->email, 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'])
            ->assertRedirect('/login');

        $this->post('/login', ['identifier' => $owner->email, 'password' => self::PASSWORD])->assertSessionHasErrors('identifier');
        $this->post('/login', ['identifier' => $owner->email, 'password' => 'brand-new-pass'])->assertRedirect('/');
        $this->assertAuthenticatedAs($owner);
    }

    public function test_password_recovery_does_not_reveal_whether_an_email_exists(): void
    {
        Notification::fake();
        $a = $this->post('/forgot-password', ['email' => 'nobody@example.test'])->getSession()->get('status');
        $owner = $this->registerBusiness();
        $b = $this->post('/forgot-password', ['email' => $owner->email])->getSession()->get('status');
        $this->assertSame($a, $b);
        Notification::assertSentToTimes($owner, ResetPassword::class, 1);
    }

    public function test_signed_in_users_are_bounced_from_login_and_guests_from_app(): void
    {
        $owner = $this->registerBusiness();
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/roles')->assertRedirect('/login');
        $this->actingAs($owner)->get('/login')->assertRedirect('/');
    }

    public function test_optional_signin_authorization_code_flow(): void
    {
        Mail::fake();
        $owner = $this->registerBusiness();
        app(Settings::class)->set($owner->business, 'auth_enabled', true);
        app(Settings::class)->set($owner->business, 'auth_signin', true);

        $this->post('/login', ['identifier' => $owner->email, 'password' => self::PASSWORD])->assertRedirect('/login/code');
        $this->assertGuest(); // password alone is not enough
        $code = null;
        Mail::assertSent(AuthorizationCodeMail::class, function ($m) use (&$code) {
            $code = $m->code;

            return true;
        });
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->post('/login/code', ['code' => $wrong])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->post('/login/code', ['code' => $code])->assertRedirect('/');
        $this->assertAuthenticatedAs($owner);
    }

    public function test_authorization_code_expires_after_15_minutes(): void
    {
        Mail::fake();
        $owner = $this->registerBusiness();
        app(Settings::class)->set($owner->business, 'auth_enabled', true);
        app(Settings::class)->set($owner->business, 'auth_signin', true);
        $this->post('/login', ['identifier' => $owner->email, 'password' => self::PASSWORD]);
        $code = null;
        Mail::assertSent(AuthorizationCodeMail::class, function ($m) use (&$code) {
            $code = $m->code;

            return true;
        });

        $this->travel(16)->minutes();
        $this->post('/login/code', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_code_not_required_when_master_toggle_is_off(): void
    {
        $owner = $this->registerBusiness();
        app(Settings::class)->set($owner->business, 'auth_signin', true); // sub-toggle on, master off
        $this->post('/login', ['identifier' => $owner->email, 'password' => self::PASSWORD])->assertRedirect('/');
        $this->assertAuthenticatedAs($owner);
    }

    public function test_sign_in_failure_and_success_are_written_to_the_activity_log_with_ip(): void
    {
        $owner = $this->registerBusiness();
        $this->post('/login', ['identifier' => $owner->email, 'password' => 'wrong-pass1']);
        $this->post('/login', ['identifier' => $owner->email, 'password' => self::PASSWORD]);

        $logs = ActivityLog::withoutGlobalScope('business')->where('user_id', $owner->id)->where('module', 'Auth')->get();
        $this->assertTrue($logs->contains(fn ($l) => $l->action === 'sign-in failed' && $l->status === 'failed'));
        $this->assertTrue($logs->contains(fn ($l) => $l->action === 'sign-in' && $l->status === 'success'));
        $this->assertNotNull($logs->first()->ip_address);
    }

    public function test_change_password_requires_current_password_and_min_8(): void
    {
        $owner = $this->registerBusiness();
        $this->signedIn($owner)->put('/my-account/password', ['current_password' => 'wrong', 'password' => 'newpassword1', 'password_confirmation' => 'newpassword1'])->assertSessionHasErrors('current_password');
        $this->signedIn($owner)->put('/my-account/password', ['current_password' => self::PASSWORD, 'password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->signedIn($owner)->put('/my-account/password', ['current_password' => self::PASSWORD, 'password' => 'newpassword1', 'password_confirmation' => 'newpassword1'])->assertSessionHas('success');
        $this->assertTrue(\Hash::check('newpassword1', $owner->fresh()->password));
    }

    public function test_deactivated_user_is_signed_out_on_next_request(): void
    {
        $owner = $this->registerBusiness();
        $cashier = $this->addMember($owner, 'Accountant');
        $this->signedIn($cashier)->get('/sales')->assertOk();
        $cashier->update(['status' => 'inactive']);
        $this->signedIn($cashier->fresh())->get('/sales')->assertRedirect('/login');
    }
}
