<?php

namespace App\Services;

/** The bank details printed on invoices, one set for each of the client's accounts. */
class InvoiceAccounts
{
    private const KEY = 'invoice_accounts';

    public function __construct(private Settings $settings) {}

    /** @return array<string, array{name: string, number: string, bank: string}> every account, filled in or not */
    public function all(int $businessId): array
    {
        $saved = $this->settings->getRaw($businessId, self::KEY, []);
        $blank = ['name' => '', 'number' => '', 'bank' => ''];

        return collect(config('wholesale.invoice_accounts'))
            ->mapWithKeys(fn ($label) => [$label => ($saved[$label] ?? []) + $blank])->all();
    }

    /** Only the accounts that have details. */
    public function filled(int $businessId): array
    {
        return array_filter($this->all($businessId), fn ($a) => $a['number'] !== '');
    }

    /** What one invoice shows: the account chosen for it, otherwise all of them. */
    public function forInvoice(int $businessId, ?string $chosen): array
    {
        $filled = $this->filled($businessId);

        return isset($filled[$chosen]) ? [$chosen => $filled[$chosen]] : $filled;
    }

    public function save(int $businessId, array $accounts): void
    {
        $this->settings->setRaw($businessId, self::KEY, $accounts);
    }
}
