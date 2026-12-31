<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The supplier's invoice is uploaded with the purchase and looked at later. */
class PurchaseFilesTest extends TestCase
{
    public function test_the_suppliers_invoice_is_kept_with_the_purchase(): void
    {
        Storage::fake('local');
        $owner = $this->registerBusiness();
        $manager = $this->addMember($owner, 'Manager');
        $product = Product::create(['business_id' => $owner->business_id, 'name' => 'Malt', 'sku' => 'MALT', 'unit' => 'Cases',
            'selling_price' => 850000, 'cost' => 720000, 'stock' => 10]);
        $nbc = Supplier::create(['business_id' => $owner->business_id, 'name' => 'NBC']);
        $form = ['token' => (string) Str::uuid(), 'supplier_id' => $nbc->id, 'purchase_date' => now('Africa/Lagos')->toDateString(),
            'payment' => 'none', 'items' => [['what' => "{$product->id}::", 'qty' => '5', 'cost' => '7000']]];
        $photo = fn () => UploadedFile::fake()->image('nbc invoice.jpg', 800, 1000);

        $this->signedIn($owner)->post('/purchases', $form + ['invoice_files' => [$photo()]])->assertSessionHasNoErrors();
        $this->post('/purchases', $form + ['invoice_files' => [$photo()]]); // pressed twice
        $purchase = Purchase::firstOrFail();
        $this->assertCount(1, $purchase->files);

        $url = "/purchases/{$purchase->id}/files/{$purchase->files[0]['id']}";
        $this->get("/purchases/{$purchase->id}")->assertOk()->assertSee('View nbc invoice.jpg')->assertSee($url)->assertSee('Remove');
        $this->get('/purchases')->assertSee("📎 Supplier's invoice", false);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        // More can be added later; only pictures and PDFs.
        $this->signedIn($manager)->post("/purchases/{$purchase->id}/files", ['invoice_files' => [UploadedFile::fake()->create('page2.pdf', 100, 'application/pdf')]])->assertSessionHasNoErrors();
        $this->post("/purchases/{$purchase->id}/files", ['invoice_files' => [UploadedFile::fake()->create('virus.html', 10, 'text/html')]])->assertSessionHasErrors('invoice_files.0');
        $this->assertCount(2, $purchase->fresh()->files);

        // Only the owner removes one.
        $this->signedIn($manager)->delete($url)->assertForbidden();
        $this->signedIn($this->addMember($owner, 'Accountant'))->get($url)->assertForbidden();
        $this->signedIn($this->registerBusiness())->get($url)->assertNotFound();
        $this->signedIn($owner)->delete($url)->assertSessionHasNoErrors();
        $this->assertCount(1, $purchase->fresh()->files);
        $this->get($url)->assertNotFound();
        $this->assertCount(1, Storage::disk('local')->allFiles('purchase-invoices'));

        auth()->logout();
        $this->get("/purchases/{$purchase->id}/files/{$purchase->fresh()->files[0]['id']}")->assertRedirect('/login');
    }

    /** The figures on the client's own NBC invoice 2007920096. */
    public function test_excise_and_vat_add_up_as_on_the_suppliers_invoice(): void
    {
        $owner = $this->registerBusiness();
        $nbc = Supplier::create(['business_id' => $owner->business_id, 'name' => 'NBC']);
        // [quantity, cost each, excise each]; the 7 free cases cost nothing, the promo comes off the unit price.
        $invoice = [['100', '3078.79', '84'], ['215', '3078.79', '84'], ['2', '19429.28', '105.60'], ['2', '19429.28', '105.60'],
            ['100', '5461.40', '120'], ['170', '5461.40', '120'], ['7', '0', ''], ['2', '4370.61', '48']];
        $items = [];
        foreach ($invoice as $n => [$qty, $cost, $excise]) {
            $drink = Product::create(['business_id' => $owner->business_id, 'name' => "Drink $n", 'sku' => "D$n", 'unit' => 'Cases', 'selling_price' => 2500000, 'cost' => 100000, 'stock' => 0]);
            $items[] = ['what' => "{$drink->id}::", 'qty' => $qty, 'cost' => $cost, 'excise' => $excise];
        }

        $this->signedIn($owner)->get('/purchases/create')->assertSee('Total Qty Rcvd')->assertDontSee('Excise Tax Nig.')->assertDontSee('Total Rebate Value Base')->assertDontSee('Tax %');
        $this->post('/purchases', ['token' => (string) Str::uuid(), 'supplier_id' => $nbc->id, 'purchase_date' => now('Africa/Lagos')->toDateString(),
            'payment' => 'full', 'method' => 'Cash', 'tax_rate' => '7.5', 'items' => $items])->assertSessionHasNoErrors();

        $purchase = Purchase::firstOrFail();
        $this->assertSame(253085519, $purchase->subtotal);
        $this->assertSame(5937840, $purchase->excise);
        $this->assertSame(19426752, $purchase->tax);
        $this->assertSame(278450111, $purchase->total);
        $this->get("/purchases/{$purchase->id}")->assertSee('598')->assertDontSee('₦2,590,233.59')->assertDontSee('₦2,784,501.11');

        // Sending everything back takes the whole total off, excise included.
        $this->post("/purchases/{$purchase->id}/return", ['token' => (string) Str::uuid(), 'reason' => 'damaged', 'confirm' => '1',
            'qty' => $purchase->items()->pluck('quantity', 'id')->map(fn ($q) => (string) (float) $q)->all()])->assertSessionHasNoErrors();
        $this->assertSame(278450111, $purchase->fresh()->returned_total);
    }
}
