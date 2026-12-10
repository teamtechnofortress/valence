<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\Customer;
use App\Models\Product;
use App\Services\Credits;
use App\Support\BusinessContext;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Starts an empty business from the client's "Daily Record" spreadsheet: its drinks (price and
 * closing stock), its salesmen and what each of them owes (the sheet's GRAND TOTAL row).
 * Everything loaded can be changed afterwards on the ordinary screens by the owner.
 */
class LoadDailySheetCommand extends Command
{
    protected $signature = 'valence:load-daily-sheet {file : The .xlsx file} {--business= : Business ID, needed only when there is more than one}';

    protected $description = 'Load drinks, closing stock, salesmen and their debts from the Daily Record spreadsheet';

    public function handle(Credits $credits): int
    {
        $code = $this->option('business');
        $found = Business::when($code, fn ($q) => $q->where('code', $code))->get();
        if ($found->count() !== 1) {
            $this->error($found->isEmpty() ? 'No such business.' : 'There is more than one business. Add --business=ID.');

            return self::FAILURE;
        }
        $business = $found->first();
        app(BusinessContext::class)->set($business->id, $business->store?->id);
        if (Product::exists()) {
            $this->error('This business already has products. Run valence:clear-test-data first; nothing was loaded.');

            return self::FAILURE;
        }
        $owner = $business->users()->get()->first(fn ($u) => $u->isOwner());

        try {
            [$date, $drinks, $salesmen] = $this->read($this->argument('file'));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Sheet dated {$date}, for {$business->name}:");
        $this->line(count($drinks).' drinks, '.array_sum(array_column($drinks, 'stock')).' in stock, worth '
            .Money::format(array_sum(array_map(fn ($d) => (int) round($d['price'] * $d['stock']), $drinks))));
        $this->table(['Salesman', 'Owes'], array_map(fn ($s) => [$s['name'], Money::format($s['owes'])], $salesmen));
        if (! $this->confirm('Load these figures?')) {
            $this->info('Nothing was loaded.');

            return self::FAILURE;
        }

        auth()->setUser($owner);
        DB::transaction(function () use ($business, $owner, $drinks, $salesmen, $date, $credits) {
            foreach ($drinks as $n => $drink) {
                Product::create(['business_id' => $business->id, 'store_id' => $business->store?->id, 'name' => $drink['name'],
                    'sku' => 'DRK-'.str_pad((string) ($n + 1), 3, '0', STR_PAD_LEFT), 'unit' => $drink['unit'],
                    'cost' => $drink['price'], 'selling_price' => $drink['price'], 'stock' => $drink['stock'], 'status' => 'active']);
            }
            foreach ([...$salesmen, ['name' => 'Special Event', 'owes' => 0]] as $s) {
                $customer = Customer::firstOrCreate(['name' => $s['name']], ['business_id' => $business->id, 'type' => Customer::SALESMAN, 'status' => 'active']);
                if ($s['owes'] > 0) {
                    $credits->recordDebt($owner, ['token' => (string) Str::uuid(), 'customer_id' => $customer->id, 'amount' => $s['owes'], 'paid' => 0,
                        'started_on' => $date, 'description' => 'Old debt from the daily record', 'notes' => null]);
                }
            }
        });
        $this->info('Loaded.');

        return self::SUCCESS;
    }

    /** @return array{0: string, 1: list<array{name: string, unit: string, price: int, stock: float}>, 2: list<array{name: string, owes: int}>} */
    private function read(string $file): array
    {
        $cells = $this->cells($file);
        $column = fn (int $row, string $text) => array_search($text, array_map(fn ($v) => strtoupper(trim($v)), $cells[$row] ?? []), true);
        $price = $column(2, 'COST PRICE');
        $closing = $column(1, 'CLOSING STOCK');
        $total = null;
        foreach ($cells as $n => $row) {
            if (strtoupper(trim($row['A'] ?? '')) === 'GRAND TOTAL') {
                $total = $n;
            }
        }
        if (! preg_match('#^\D*(\d{1,2})/+(\d{1,2})/+(\d{4})#', $cells[1]['A'] ?? '', $d) || ! $price || ! $closing || ! $total) {
            throw new \RuntimeException('That is not laid out like the Daily Record sheet (date in A1, COST PRICE, CLOSING STOCK and GRAND TOTAL).');
        }
        $kobo = fn ($value) => (int) round((float) $value * 100);

        $drinks = [];
        for ($n = 3; trim($cells[$n]['A'] ?? '') !== ''; $n++) {
            $name = strtoupper(preg_replace('/\s+/', ' ', trim($cells[$n]['A'])));
            // The "empties" line is bottles to give back, not a drink.
            if (str_starts_with($name, 'EMPTIES')) {
                continue;
            }
            $drinks[] = [
                'name' => $name,
                'unit' => match (true) {
                    str_contains($name, 'RGB') => 'Crate',
                    (bool) preg_match('/JACK|GROUSE/', $name) => 'Bottle',
                    str_contains($name, 'BISCUIT') => 'Carton',
                    default => 'Pack',
                },
                'price' => $kobo($cells[$n][$price] ?? 0),
                'stock' => (float) ($cells[$n][$closing] ?? 0),
            ];
        }

        // A salesman has a name above "QTY SOLD" with an "AMOUNT" column beside it.
        $salesmen = [];
        foreach ($cells[1] as $at => $name) {
            $next = $at;
            $next++;
            if (trim($name) !== '' && strtoupper(trim($cells[2][$at] ?? '')) === 'QTY SOLD' && strtoupper(trim($cells[2][$next] ?? '')) === 'AMOUNT') {
                $salesmen[] = ['name' => Str::title(trim($name)), 'owes' => max(0, $kobo($cells[$total][$next] ?? 0))];
            }
        }

        return [sprintf('%04d-%02d-%02d', $d[3], $d[2], $d[1]), $drinks, $salesmen];
    }

    /** The first sheet as [row number => [column letters => value]]. Formulas give their saved result. */
    private function cells(string $file): array
    {
        $zip = new ZipArchive;
        if (! is_file($file) || $zip->open($file) !== true || ($sheet = $zip->getFromName('xl/worksheets/sheet1.xml')) === false) {
            throw new \RuntimeException("Cannot read {$file} as an Excel file.");
        }
        $text = fn (\SimpleXMLElement $node) => implode('', array_map('strval', $node->xpath('.//*[local-name()="t"]')));
        $shared = [];
        if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            foreach (simplexml_load_string($xml)->si as $si) {
                $shared[] = $text($si);
            }
        }
        $cells = [];
        foreach (simplexml_load_string($sheet)->sheetData->row as $row) {
            foreach ($row->c as $c) {
                preg_match('/^([A-Z]+)(\d+)$/', (string) $c['r'], $at);
                $cells[(int) $at[2]][$at[1]] = match ((string) $c['t']) {
                    's' => $shared[(int) $c->v] ?? '',
                    'inlineStr' => $text($c),
                    default => (string) $c->v,
                };
            }
        }
        $zip->close();

        return $cells;
    }
}
