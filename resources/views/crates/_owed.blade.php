{{-- Printed on invoices and delivery notes: what this customer owes in crates right now. --}}
@php $owedCrates = app(\App\Services\Crates::class)->forCustomer($customerId)->filter(fn ($r) => $r->balance > 0); @endphp
@if($owedCrates->isNotEmpty())
<p class="crates-owed"><b>Empty crates held by this customer:</b> {{ $owedCrates->map(fn ($r) => number_format($r->balance).' × '.$r->crateType->name)->implode(', ') }}</p>
@endif
