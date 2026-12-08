<?php

namespace Tests\Feature;

use App\Services\Checkout;
use App\Models\ActivityLog;
use App\Models\Business;
use App\Models\TaxRate;
use App\Services\Settings;
use App\Support\Format;
use App\Support\TaxCalculator;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Section 16 (settings storage), Section 1 (Nigerian defaults, configurable VAT) and discount-limit defaults (Section 7/16). */
class SettingsTest extends TestCase
{
    public function test_defaults_match_section_16(): void
    {
        $owner = $this->registerBusiness();
        $s = app(Settings::class);
        $b = $owner->business;
        $expect = [
            'currency' => 'NGN', 'timezone' => 'Africa/Lagos', 'date_format' => 'DD/MM/YYYY', 'time_format' => '24h',
            'low_stock_threshold' => 10, 'expiry_alert' => true, 'expiry_alert_days' => 30, 'barcode' => true, 'auto_sku' => true,
            'track_expiry' => true, 'track_batches' => true, 'negative_stock' => false, 'sell_below_cost' => false,
            'tax_mode' => 'exclusive', 'cash_register' => true,
            'credit_term_days' => 30, 'reminder_early_days' => 3, 'reminder_overdue_every_days' => 7,
            'stock_adjust_auto_approve_below' => 0, 'auth_enabled' => false,
        ];
        foreach ($expect as $k => $v) {
            $this->assertSame($v, $s->get($b, $k), $k);
        }
    }

    public function test_payment_method_defaults_come_from_section_1_and_custom_methods_can_be_added(): void
    {
        $owner = $this->registerBusiness();
        $methods = app(Settings::class)->get($owner->business, 'enabled_payment_methods');
        foreach (config('wholesale.payment_methods') as $m) {
            $this->assertContains($m, $methods);
        }
        $this->signedIn($owner)->put('/settings/sales_pos', ['display_mode' => 'grid', 'custom_payment_methods' => "PalmPay\nKuda", 'enabled_payment_methods' => ['Cash', 'PalmPay']])->assertSessionHas('success');
        $this->assertSame(['PalmPay', 'Kuda'], app(Settings::class)->get($owner->business, 'custom_payment_methods'));
        $this->assertSame(['Cash', 'PalmPay'], app(Settings::class)->get($owner->business, 'enabled_payment_methods'));
    }

    public function test_owner_can_save_settings_and_they_persist_per_business(): void
    {
        $a = $this->registerBusiness();
        $b = $this->registerBusiness();
        $this->signedIn($a)->put('/settings/preferences', [
            'currency' => 'NGN', 'timezone' => 'Africa/Lagos', 'date_format' => 'YYYY-MM-DD', 'time_format' => '12h',
            'low_stock_threshold' => 25, 'expiry_alert' => '1', 'expiry_alert_days' => 45, 'barcode' => '1', 'negative_stock' => '1',
        ])->assertSessionHas('success');

        $s = app(Settings::class);
        $s->forget();
        $this->assertSame(25, $s->get($a->business, 'low_stock_threshold'));
        $this->assertSame('YYYY-MM-DD', $s->get($a->business, 'date_format'));
        $this->assertTrue($s->get($a->business, 'negative_stock'));
        $this->assertFalse($s->get($a->business, 'auto_sku'), 'unticked checkbox stores false');
        // business B untouched
        $this->assertSame(10, $s->get($b->business, 'low_stock_threshold'));
        $this->assertSame('DD/MM/YYYY', $s->get($b->business, 'date_format'));
        $this->assertTrue(ActivityLog::withoutGlobalScope('business')->where('module', 'Settings')->where('business_id', $a->business_id)->exists());
    }

    public function test_settings_validation_rejects_bad_values_and_money_is_stored_as_integer_kobo(): void
    {
        $owner = $this->registerBusiness();
        $o = $this->signedIn($owner);
        $o->put('/settings/preferences', ['date_format' => 'banana', 'timezone' => 'Africa/Lagos', 'currency' => 'NGN', 'time_format' => '24h', 'low_stock_threshold' => -5, 'expiry_alert_days' => 30])
            ->assertSessionHasErrors();
        $o->put('/settings/crates', ['stock_adjust_auto_approve_below' => '2,500.50'])->assertSessionHas('success');
        $s = app(Settings::class);
        $s->forget();
        $this->assertSame(250050, $s->get($owner->business, 'stock_adjust_auto_approve_below'));
        $o->get('/settings/crates')->assertSee('₦2,500.50');
    }

    public function test_unknown_settings_group_is_404_and_excluded_modules_have_no_settings(): void
    {
        $o = $this->signedIn($this->registerBusiness());
        $o->get('/settings/nonsense')->assertNotFound();
        $groups = array_keys(config('settings.groups'));
        foreach (['restaurant', 'hotel', 'online_shop', 'price_checker', 'pharmacy', 'ai', 'ai_assistant'] as $g) {
            $this->assertNotContains($g, $groups);
        }
        $keys = implode(' ', array_keys(\App\Services\Settings::definitions()));
        foreach (['restaurant', 'hotel', 'online_shop', 'price_check', 'pharmacy', 'ai_'] as $needle) {
            $this->assertStringNotContainsString($needle, $keys);
        }
    }

    public function test_default_vat_is_a_configurable_tax_record_not_a_hard_coded_rate(): void
    {
        $owner = $this->registerBusiness();
        $tax = TaxRate::where('business_id', $owner->business_id)->firstOrFail();
        $this->assertSame('VAT', $tax->name);
        $this->assertSame('7.500', (string) $tax->rate);
        $this->assertTrue($tax->is_default);

        // change the rate in Settings -> Tax: calculations and UI examples follow immediately
        $o = $this->signedIn($owner);
        $o->put("/settings-tax/records/{$tax->id}", ['name' => 'VAT', 'rate' => '12.5', 'scope' => 'business', 'is_default' => 1, 'is_active' => 1])->assertSessionHas('success');
        $fresh = $tax->fresh();
        $this->assertSame('12.500', (string) $fresh->rate);
        $this->assertSame(1_250_000, TaxCalculator::exclusiveTax(10_000_000, $fresh->rate));
        $o->get('/settings/tax')->assertSee('Worked examples at 12.5%')->assertSee('₦112,500.00');
        $this->assertTrue(ActivityLog::withoutGlobalScope('business')->where('description', 'like', '%rate 7.500% → 12.500%%')->exists());

        // second named tax, becomes default; only one default at a time
        $o->post('/settings-tax/records', ['name' => 'Levy', 'rate' => '2', 'scope' => 'category', 'is_default' => 1, 'is_active' => 1]);
        $this->assertSame(1, TaxRate::where('business_id', $owner->business_id)->where('is_default', true)->count());
        $o->post('/settings-tax/records', ['name' => 'Bad', 'rate' => '150', 'scope' => 'business'])->assertSessionHasErrors('rate');
    }

    public function test_tax_page_shows_the_section_21_worked_examples_in_naira(): void
    {
        $o = $this->signedIn($this->registerBusiness());
        $o->get('/settings/tax')->assertOk()
            ->assertSee('₦100,000.00 + 7.5% = ₦107,500.00', false)
            ->assertSee('a ₦107,500.00 price at 7.5% contains ₦7,500.00 tax', false)
            ->assertSee('Exclusive')->assertSee('Inclusive');
    }

    public function test_tax_mode_and_show_tax_on_receipt_are_stored(): void
    {
        $owner = $this->registerBusiness();
        $this->signedIn($owner)->put('/settings/tax', ['tax_mode' => 'inclusive'])->assertSessionHas('success');
        $s = app(Settings::class);
        $s->forget();
        $this->assertSame('inclusive', $s->get($owner->business, 'tax_mode'));
        $this->assertFalse($s->get($owner->business, 'show_tax_on_receipt'));
    }

    public function test_no_vat_rate_is_hard_coded_in_application_code(): void
    {
        $offenders = [];
        foreach (File::allFiles(app_path()) as $file) {
            // scan code tokens only — comments may illustrate with the Section 21 example
            $code = '';
            foreach (token_get_all(File::get($file->getPathname())) as $t) {
                if (is_array($t) && ! in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $code .= $t[1];
                } elseif (is_string($t)) {
                    $code .= $t;
                }
            }
            if (preg_match('/(?<![\d.])7\.5(?![\d])|0\.075/', $code)) {
                $offenders[] = $file->getRelativePathname();
            }
        }
        // The only allowed mention of the default is config/wholesale.php (seeded as an editable record).
        $this->assertSame([], $offenders, 'Hard-coded VAT figure found in: '.implode(', ', $offenders));
        $this->assertStringContainsString("'tax_rate' => 7.5", File::get(config_path('wholesale.php')));
    }

    public function test_discount_limits_default_owner_100_manager_10_others_0_and_are_editable(): void
    {
        $owner = $this->registerBusiness();
        $s = app(Settings::class);
        $roles = fn ($n) => $this->role($owner, $n)->id;
        $this->assertSame(100.0, $s->maxDiscountFor($owner->business, $roles('Owner')));
        $this->assertSame(10.0, $s->maxDiscountFor($owner->business, $roles('Manager')));
        foreach (['Accountant', 'Store Keeper', 'Staff'] as $r) {
            $this->assertSame(0.0, $s->maxDiscountFor($owner->business, $roles($r)), $r);
        }

        $o = $this->signedIn($owner);
        $limits = [$roles('Owner') => 100, $roles('Manager') => 15, $roles('Accountant') => 2.5, $roles('Store Keeper') => 0, $roles('Staff') => 0];
        $o->put('/settings/discount_limits', ['limits' => $limits])->assertSessionHas('success');
        $s->forget();
        $this->assertSame(15.0, $s->maxDiscountFor($owner->business, $roles('Manager')));
        $this->assertSame(2.5, $s->maxDiscountFor($owner->business, $roles('Accountant')));
        $o->put('/settings/discount_limits', ['limits' => [$roles('Accountant') => 101]])->assertSessionHasErrors('limits.'.$roles('Accountant'));
        $o->get('/settings/discount_limits')->assertSee('Discount Limits')->assertSee('Accountant');
    }

    public function test_business_details_use_nigerian_states_and_phone_validation(): void
    {
        $owner = $this->registerBusiness();
        $o = $this->signedIn($owner);
        $payload = ['store_name' => 'Hub Shop', 'name' => 'Lagos Drinks Hub', 'type' => 'Wholesale', 'email' => 'hub@example.test', 'phone' => '0803 123 4567', 'street' => '12 Allen Avenue', 'city' => 'Ikeja', 'state' => 'Lagos'];
        $o->put('/settings/business', $payload)->assertSessionHas('success');
        $b = Business::find($owner->business_id);
        $this->assertSame('+2348031234567', $b->phone);
        $this->assertSame('NG', $b->country);
        $o->put('/settings/business', ['state' => 'California'] + $payload)->assertSessionHasErrors('state');
        $o->put('/settings/business', ['phone' => '555-1234'] + $payload)->assertSessionHasErrors('phone');
        $this->assertCount(37, config('wholesale.states'));      // 36 states + FCT
        $o->get('/settings/business')->assertSee('Business ID')->assertSee($b->code)->assertSee('Nigeria');
    }

    public function test_receipt_settings_hold_the_business_own_bank_details_never_a_hard_coded_bank(): void
    {
        $owner = $this->registerBusiness();
        $o = $this->signedIn($owner);
        $o->put('/settings/receipts', ['receipt_style' => 'modern', 'tax_id' => '12345678-0001', 'payment_instructions' => 'GTBank 0123456789 — Adewale Drinks Ltd',
            'receipt_paper_width' => '80', 'receipt_margin' => 2, 'receipt_text_size' => 'medium', 'receipt_print_quality' => 'normal', 'receipt_show_logo' => 1])->assertSessionHas('success');
        $this->assertSame('GTBank 0123456789 — Adewale Drinks Ltd', app(Settings::class)->get($owner->business, 'payment_instructions'));
        $this->assertSame('', app(Settings::class)->get($this->registerBusiness()->business, 'payment_instructions'));
    }

    public function test_dates_money_and_times_use_nigerian_formats_by_default_and_follow_preferences(): void
    {
        $owner = $this->registerBusiness();
        $this->signedIn($owner)->get('/dashboard'); // binds the tenant context for the formatters
        $moment = '2026-12-02 23:30:00'; // UTC => 00:30 on 03/12 in Lagos (UTC+1)

        $this->assertSame('₦1,234,567.89', Format::money(123456789));
        $this->assertSame('03/12/2026', Format::date($moment));
        $this->assertSame('03/12/2026 00:30', Format::dateTime($moment));
        $this->assertSame('—', Format::date(null));

        $s = app(Settings::class);
        $s->set($owner->business, 'date_format', 'YYYY-MM-DD');
        $s->set($owner->business, 'time_format', '12h');
        $this->assertSame('2026-12-03 12:30 AM', Format::dateTime($moment));
        $this->assertSame('en-NG', config('wholesale.html_lang'));
        $this->get('/dashboard')->assertSee('lang="en-NG"', false);
    }

    public function test_settings_navigation_has_every_section_16_group_and_no_dead_switches(): void
    {
        $html = $this->signedIn($this->registerBusiness())->get('/settings/business')->assertOk()->getContent();
        foreach (['Business Details', 'Preferences', 'Authorization', 'Sales &amp; POS', 'Tax', 'Receipts', 'Presale &amp; Dockets', 'Credit &amp; Reminders', 'Discount Limits', 'Crates &amp; Stock Count', 'Profile', 'Security'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->signedIn($this->registerBusiness())->get('/settings/authorization')->assertSee('Master toggle')->assertSee('15 minutes');
    }

    public function test_a_new_business_charges_no_vat_and_the_menu_follows_the_client(): void
    {
        config(['wholesale.defaults.tax_active' => false]);
        $owner = $this->registerBusiness();

        $this->signedIn($owner);
        $this->assertSame('0', app(Checkout::class)->taxFor($owner->business_id)['rate']);
        $this->get('/dashboard')->assertSee('Salesmen')->assertDontSee('(POS)')
            ->assertDontSee('/brands/manage')->assertDontSee('href="'.route('services.index').'"', false);
        $this->get('/sales/create')->assertOk()->assertDontSee('data-tab="service"', false);
    }
}
