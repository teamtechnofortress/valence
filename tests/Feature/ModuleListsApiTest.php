<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Category;
use App\Models\Expense;
use App\Models\Supplier;
use App\Models\User;
use Tests\TestCase;

/** The website's menu lists on the phone: same permissions, same figures. */
class ModuleListsApiTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->registerBusiness();
        auth()->logout();
    }

    private function phone(User $user): static
    {
        return $this->withToken(ApiToken::issue($user, 'Test phone'));
    }

    public function test_every_menu_list_opens_for_the_owner_and_answers_in_the_same_shape(): void
    {
        $this->phone($this->owner);

        foreach (['saved', 'returns', 'credits', 'registers', 'categories', 'stock-adjustments', 'damaged-stock', 'batches', 'crates', 'deliveries', 'purchases', 'suppliers', 'expenses'] as $list) {
            $this->getJson("/api/v1/{$list}")->assertOk()
                ->assertJsonStructure(['data', 'meta' => ['current_page', 'last_page'], 'cards', 'chips' => ['param', 'options']]);
        }
    }

    public function test_the_phone_lists_the_same_suppliers_expenses_and_categories_as_the_website(): void
    {
        $business = $this->owner->business_id;
        Supplier::create(['business_id' => $business, 'name' => 'Nigerian Bottling', 'phone' => '08030000000', 'contact_person' => 'Ngozi']);
        Category::create(['business_id' => $business, 'name' => 'Soft drinks']);
        Expense::create(['business_id' => $business, 'user_id' => $this->owner->id, 'client_token' => 'one', 'category' => 'Rent', 'amount' => 250000, 'expense_date' => '2026-12-01', 'note' => 'Shop rent']);
        $this->phone($this->owner);

        $this->getJson('/api/v1/suppliers?q=Bottl')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Nigerian Bottling')->assertJsonPath('data.0.right', '08030000000');
        $this->getJson('/api/v1/categories')->assertOk()->assertJsonPath('data.0.title', 'Soft drinks')->assertJsonPath('data.0.right', '0 products');
        $this->getJson('/api/v1/expenses')->assertOk()->assertJsonPath('data.0.title', 'Rent')->assertJsonPath('data.0.right', money(250000));
        $this->getJson('/api/v1/expenses?category=Salaries')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_member_without_the_permission_cannot_open_a_list(): void
    {
        $this->phone($this->addMember($this->owner, 'Staff'));

        foreach (['purchases', 'suppliers', 'expenses', 'reports'] as $list) {
            $this->getJson("/api/v1/{$list}")->assertForbidden();
        }
    }

    public function test_reports_open_on_the_phone_with_their_cards_and_tables(): void
    {
        $this->phone($this->owner);

        $this->getJson('/api/v1/reports')->assertOk()->assertJsonFragment(['id' => 'sales', 'title' => 'Sales Report']);
        $this->getJson('/api/v1/reports/sales?from=2026-12-01&to=2026-12-31')->assertOk()
            ->assertJsonStructure(['title', 'from', 'to', 'cards', 'sections' => [['title', 'rows']]]);
        $this->getJson('/api/v1/reports/nonsense')->assertNotFound();
        $this->getJson('/api/v1/reports/sales?from=2026-12-31&to=2026-12-01')->assertUnprocessable();
    }
}
