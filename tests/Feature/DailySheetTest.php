<?php

namespace Tests\Feature;

use App\Models\Credit;
use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Tests\TestCase;
use ZipArchive;

class DailySheetTest extends TestCase
{
    private function sheet(): string
    {
        $rows = [
            1 => ['A' => 'DATE: 9//12/2026', 'B' => 'OPENING', 'C' => 'ADE', 'E' => 'CLOSING STOCK'],
            2 => ['B' => 'COST PRICE', 'C' => 'QTY SOLD', 'D' => 'AMOUNT'],
            3 => ['A' => '50cl  RGB Coke', 'B' => '3400', 'E' => '12'],
            4 => ['A' => 'EMPTIES', 'B' => '1000', 'E' => '5'],
            5 => ['A' => 'Eva Water', 'B' => '1500.50', 'E' => '0'],
            8 => ['A' => 'GRAND TOTAL', 'D' => '250000'],
        ];
        $xml = '<worksheet><sheetData>';
        foreach ($rows as $n => $cells) {
            $xml .= "<row r=\"$n\">";
            foreach ($cells as $column => $value) {
                $xml .= "<c r=\"$column$n\" t=\"inlineStr\"><is><t>$value</t></is></c>";
            }
            $xml .= '</row>';
        }
        $file = tempnam(sys_get_temp_dir(), 'sheet');
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::OVERWRITE);
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml.'</sheetData></worksheet>');
        $zip->close();

        return $file;
    }

    public function test_the_sheet_is_loaded_once_and_the_owner_can_correct_the_debt(): void
    {
        $owner = $this->registerBusiness();
        $file = $this->sheet();

        $this->artisan('valence:load-daily-sheet', ['file' => $file])->expectsConfirmation('Load these figures?', 'yes')->assertSuccessful();

        $this->assertSame(['50CL RGB COKE', 'EVA WATER'], Product::orderBy('id')->pluck('name')->all());
        $coke = Product::orderBy('id')->first();
        $this->assertSame([340000, 340000, 'Crate', 12.0], [$coke->selling_price, $coke->cost, $coke->unit, (float) $coke->stock]);
        $this->assertEqualsCanonicalizing(['Ade', 'Special Event'], Customer::where('type', Customer::SALESMAN)->pluck('name')->all());
        $debt = Credit::sole();
        $this->assertSame([25000000, '2026-12-09'], [(int) $debt->amount_owed, $debt->started_on->toDateString()]);

        // A second run must not double anything.
        $this->artisan('valence:load-daily-sheet', ['file' => $file])->assertFailed();
        $this->assertSame(2, Product::count());

        $accountant = $this->addMember($owner, 'Accountant');
        $this->signedIn($accountant)->put("/credits/{$debt->id}", ['amount' => '1', 'started_on' => '2026-12-09'])->assertForbidden();
        $this->delete("/credits/{$debt->id}")->assertForbidden();

        $this->signedIn($owner)->get("/credits/{$debt->id}")->assertSee('Change this debt');
        $this->put("/credits/{$debt->id}", ['amount' => '180,000', 'started_on' => '2026-12-09', 'description' => 'From the new sheet'])->assertSessionHasNoErrors();
        $this->assertSame(18000000, (int) $debt->fresh()->amount_owed);
        $this->delete("/credits/{$debt->id}")->assertSessionHasNoErrors();
        $this->assertSame(0, Credit::count());
    }
}
