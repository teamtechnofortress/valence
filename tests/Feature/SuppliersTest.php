<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Suppliers — spec Section 10. */
class SuppliersTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->registerBusiness();
    }

    private function add(array $over = [], ?User $by = null): TestResponse
    {
        return $this->signedIn($by ?? $this->owner)->from('/suppliers/create')->post('/suppliers', $over + [
            'name' => 'Nigerian Bottling Co', 'contact_person' => 'Ada Okafor', 'phone' => '0803 123 4567',
            'email' => 'orders@example.test', 'address' => '1 Plant Road', 'notes' => "Delivers on Mondays.\nCall first.",
        ]);
    }

    private function supplier(string $name = 'Nigerian Bottling Co'): Supplier
    {
        return Supplier::withoutGlobalScope('business')->where('name', $name)->firstOrFail();
    }

    public function test_a_supplier_is_added_with_every_detail(): void
    {
        $this->add()->assertSessionHasNoErrors();

        $supplier = $this->supplier();
        $this->assertSame($this->owner->business_id, $supplier->business_id);
        $this->assertSame('+2348031234567', $supplier->phone);
        $this->get('/suppliers')->assertOk()->assertSee('Nigerian Bottling Co')->assertSee('Ada Okafor')->assertSee('1 Plant Road');
        $this->get("/suppliers/{$supplier->id}")->assertOk()->assertSee('Delivers on Mondays.')->assertSee('orders@example.test');
        $this->assertTrue(ActivityLog::withoutGlobalScope('business')->where('description', 'Added supplier Nigerian Bottling Co')->exists());
    }

    public function test_only_the_name_is_required_and_bad_details_are_refused(): void
    {
        $this->add(['name' => ''])->assertSessionHasErrors('name');
        $this->add(['phone' => '12345'])->assertSessionHasErrors('phone');
        $this->add(['email' => 'not-an-email'])->assertSessionHasErrors('email');
        $this->assertSame(0, Supplier::withoutGlobalScope('business')->count());

        $this->add(['name' => 'Water Depot', 'contact_person' => '', 'phone' => '', 'email' => '', 'address' => '', 'notes' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->supplier('Water Depot')->phone);
    }

    public function test_a_supplier_is_edited(): void
    {
        $this->add();
        $supplier = $this->supplier();
        $this->get("/suppliers/{$supplier->id}/edit")->assertOk()->assertSee('Ada Okafor');

        $this->put("/suppliers/{$supplier->id}", ['name' => 'Nigerian Bottling Co', 'contact_person' => 'Bola Ige', 'phone' => '+2349031112222'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Bola Ige', $supplier->fresh()->contact_person);
        $this->assertSame('+2349031112222', $supplier->fresh()->phone);
        $this->assertNull($supplier->fresh()->notes);
    }

    public function test_suppliers_are_searched_by_name_contact_phone_and_email(): void
    {
        $this->add();
        $this->add(['name' => 'Water Depot', 'contact_person' => 'Chinedu', 'phone' => '09051234567', 'email' => 'water@example.test']);
        $this->flushSession(); // the "added" banner would otherwise name a supplier
        $this->signedIn($this->owner);

        foreach (['bottling', 'Ada', '0803 123', '+234803', 'orders@'] as $term) {
            $this->get('/suppliers?q='.urlencode($term))->assertOk()->assertSee('Nigerian Bottling Co')->assertDontSee('Water Depot');
        }
        $this->get('/suppliers?q=zzz')->assertOk()->assertSee('No suppliers match');
    }

    public function test_a_name_is_used_once_until_the_supplier_is_removed(): void
    {
        $this->add();
        $this->add()->assertSessionHasErrors('name');

        $supplier = $this->supplier();
        $this->delete("/suppliers/{$supplier->id}")->assertSessionHasNoErrors();

        // Kept for the records that will point at it, but no longer offered.
        $this->assertSoftDeleted($supplier);
        $this->assertSame(0, Supplier::count());
        $this->add()->assertSessionHasNoErrors();
    }

    public function test_roles_are_enforced_on_the_server(): void
    {
        $this->add();
        $supplier = $this->supplier();

        $keeper = $this->addMember($this->owner, 'Store Keeper');
        $this->signedIn($keeper)->get('/suppliers')->assertOk()->assertDontSee('Add Supplier');
        $this->get("/suppliers/{$supplier->id}")->assertOk()->assertDontSee('Remove Supplier');
        $this->add(['name' => 'Another'], $keeper)->assertForbidden();
        $this->put("/suppliers/{$supplier->id}", ['name' => 'Changed'])->assertForbidden();
        $this->delete("/suppliers/{$supplier->id}")->assertForbidden();

        $this->signedIn($this->addMember($this->owner, 'Accountant'))->get('/suppliers')->assertForbidden();
        $this->add(['name' => 'By manager'], $this->addMember($this->owner, 'Manager'))->assertSessionHasNoErrors();
    }

    public function test_another_business_cannot_see_or_change_a_supplier(): void
    {
        $this->add();
        $supplier = $this->supplier();
        $this->flushSession();
        $stranger = $this->registerBusiness();

        $this->signedIn($stranger)->get('/suppliers')->assertOk()->assertDontSee('Nigerian Bottling Co');
        $this->get("/suppliers/{$supplier->id}")->assertNotFound();
        $this->put("/suppliers/{$supplier->id}", ['name' => 'Taken'])->assertNotFound();
        $this->delete("/suppliers/{$supplier->id}")->assertNotFound();
        $this->add([], $stranger)->assertSessionHasNoErrors(); // the same name is fine in another business
    }
}
