@php
  $pdf = $pdf ?? false;
  $width = (int) $cfg['receipt_paper_width'];
  $margin = max(0, min(10, (int) $cfg['receipt_margin']));
  $size = ['small' => '11px', 'medium' => '12.5px', 'large' => '14px'][$cfg['receipt_text_size']] ?? '12.5px';
  $qty = fn ($q) => rtrim(rtrim((string) $q, '0'), '.');
@endphp
<!doctype html>
<html lang="{{ config('wholesale.html_lang') }}">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Receipt {{ $sale->number }}</title>
  <style>
    @if($pdf)@page { margin: 0; }@else @page { size: {{ $width }}mm auto; margin: 0; }@endif
    * { box-sizing: border-box; }
    body { margin: 0; background: #eef0f4; font: {{ $size }}/1.5 {{ $cfg['receipt_style'] === 'classic' ? '"Courier New",monospace' : 'system-ui,Arial,sans-serif' }}; color: #1d2433; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .receipt { width: {{ $width }}mm; margin: 16px auto; background: #fff; padding: 5mm {{ $margin }}mm; overflow-wrap: anywhere; border-radius: 6px; }
    h1 { font-size: 1.35em; margin: 0 0 2px; } .c { text-align: center; }
    .brand { text-align: center; padding-bottom: 8px; border-bottom: 3px solid #c8281e; margin-bottom: 10px; }
    .brand .tag { color: #c8281e; font-weight: 700; letter-spacing: .08em; margin-top: 4px; }
    .brand .no { font-weight: 600; }
    .red { color: #c8281e; }
    .label { color: #5b6477; }
    table { width: 100%; border-collapse: collapse; } td, th { vertical-align: top; padding: 3px 0; }
    td.r, th.r { text-align: right; white-space: nowrap; padding-left: 8px; }
    .meta td.r { font-weight: 600; }
    .sec { color: #c8281e; font-weight: 700; letter-spacing: .08em; margin: 12px 0 4px; }
    .dash { border: 0; border-top: 1px dashed #b8bfcc; margin: 8px 0; }
    .items th { color: #c8281e; font-size: .8em; letter-spacing: .06em; text-align: left; border-bottom: 1px solid #e3e6ee; padding: 4px 0; }
    .items th.r { text-align: right; }
    .items td { padding: 0; }
    .items .name td { font-weight: 600; padding-top: 7px; }
    .items .nums td { padding-bottom: 7px; border-bottom: 1px solid #eceef4; }
    .sums td { padding: 3px 0; }
    .total td { font-weight: 700; font-size: 1.25em; border-top: 2px solid #1d2433; padding-top: 6px; }
    .total td.r { color: #c8281e; }
    .badge { display: inline-block; background: #c8281e; color: #fff; font-weight: 700; font-size: .8em; padding: 2px 9px; border-radius: 4px; letter-spacing: .04em; }
    .notice { text-align: center; font-weight: 700; margin: 6px 0; }
    .note { border-left: 3px solid #d9a441; background: #fbf5e6; padding: 6px 9px; margin-top: 10px; }
    .foot { margin-top: 10px; padding-top: 8px; border-top: 3px solid #c8281e; text-align: center; }
    .tools { max-width: 420px; margin: 16px auto; display: flex; gap: 8px; justify-content: center; flex-wrap: wrap; font-family: system-ui, sans-serif; }
    .tools a, .tools button { font: inherit; padding: 9px 16px; border-radius: 7px; border: 1px solid #cfd4e0; background: #fff; color: #1d2433; text-decoration: none; cursor: pointer; }
    .tools button { background: #ff4d00; border-color: #ff4d00; color: #fff; }
    .toast { max-width: 420px; margin: 16px auto 0; padding: 10px 14px; border-radius: 8px; background: #e8f7ee; color: #12663a; text-align: center; font-family: system-ui, sans-serif; }
    @if($pdf) body { background: #fff; font-family: 'DejaVu Sans', sans-serif; } .receipt { width: auto; margin: 0; border-radius: 0; } @endif
    @media print { body { background: #fff; } .receipt { margin: 0; } .tools, .toast { display: none; } }
  </style>
</head>
<body>
@unless($pdf)
@if($isNew)<div class="toast" role="status">New sale of {{ money($sale->total) }} at {{ $sale->store?->name }}</div>@endif
@php $share = app(\App\Services\Slips::class)->receiptMessage($sale, $business->name); @endphp
<div class="tools">
  <button type="button" onclick="window.print()">Print receipt</button>
  @include('partials.share', ['pdf' => route('sales.receipt', $sale).'?pdf=1', 'name' => 'Receipt '.$sale->number.'.pdf', 'text' => $share, 'phone' => $sale->customer?->phone])
  @can('sales.create')<a href="{{ route('sales.create') }}">New Sale</a>@endcan
  @can('sales.complete')<a href="{{ route('sales.waiting') }}">Saved Sales</a>@endcan
</div>
@endunless

<div class="receipt">
  <div class="brand">
    <h1>{{ $business->name }}</h1>
    @if($sale->store?->address)<div>{{ $sale->store->address }}</div>@endif
    @if($sale->store?->phone ?? $business->phone)<div>{{ $sale->store?->phone ?? $business->phone }}</div>@endif
    @if($cfg['tax_id'])<div>TIN: {{ $cfg['tax_id'] }}</div>@endif
    @if($cfg['receipt_header'])<div>{!! nl2br(e($cfg['receipt_header'])) !!}</div>@endif
    <div class="tag">RECEIPT</div>
    <div class="no">{{ $sale->number }}</div>
  </div>
  @if($sale->isRefunded())<div class="notice">*** REFUNDED {{ fmt_date($sale->refund->refunded_at) }} — {{ money($sale->refund->amount) }} returned ***</div>@endif
  @if($sale->status === 'cancelled')<div class="notice">*** CANCELLED ***</div>@endif
  @foreach($sale->returns->where('value', '>', 0) as $return)
    <div class="notice">{{ $return->number }}: {{ money($return->value) }} returned {{ fmt_date($return->returned_at) }}</div>
  @endforeach
  <table class="meta">
    <tr><td class="label">Date</td><td class="r">{{ fmt_datetime($sale->sold_at) }}</td></tr>
    <tr><td class="label">Served by</td><td class="r">{{ $sale->user->name }}</td></tr>
    @if($cfg['receipt_show_customer'])
      <tr><td class="label">{{ $sale->customer?->isSalesman() ? 'Salesman' : 'Customer' }}</td><td class="r">{{ $sale->customer?->name ?? 'Walk-in Customer' }}</td></tr>
      @if($sale->customer?->phone)<tr><td class="label">Phone</td><td class="r">{{ $sale->customer->phone }}</td></tr>@endif
      @if($sale->customer)
        @foreach($customerFields as $field)
          @if(($sale->customer->custom[$field->id] ?? null) !== null)<tr><td class="label">{{ $field->label }}</td><td class="r">{{ $field->display($sale->customer->custom[$field->id]) }}</td></tr>@endif
        @endforeach
      @endif
    @endif
  </table>

  <div class="sec">ITEMS</div>
  <table class="items">
    <tr><th>ITEM / QTY</th><th class="r">PRICE</th><th class="r">TOTAL</th></tr>
    @foreach($sale->items as $item)
      <tr class="name"><td colspan="3">{{ $item->name }}</td></tr>
      <tr class="nums"><td>{{ $qty($item->quantity) }}{{ $item->bulk_unit ? ' '.$item->bulk_unit.' of '.$item->units_per_bulk : '' }}</td><td class="r">{{ money($item->unit_price) }}</td><td class="r">{{ money($item->line_total) }}</td></tr>
    @endforeach
  </table>

  <table class="sums" style="margin-top:8px">
    <tr><td class="label">Total items</td><td class="r">{{ $qty(number_format($sale->items->sum('quantity'), 3, '.', '')) }}</td></tr>
    <tr><td class="label">Subtotal</td><td class="r">{{ money($sale->subtotal) }}</td></tr>
    @if($sale->discount)<tr><td class="label">Discount</td><td class="r">-{{ money($sale->discount) }}</td></tr>@endif
    @if($cfg['show_tax_on_receipt'] && $sale->tax)
      <tr><td class="label">{{ $sale->tax_name }} {{ $qty($sale->tax_rate) }}%{{ $sale->tax_mode === 'inclusive' ? ' (included)' : '' }}</td><td class="r">{{ money($sale->tax) }}</td></tr>
    @endif
    <tr class="total"><td>TOTAL</td><td class="r">{{ money($sale->total) }}</td></tr>
    @foreach($sale->payments as $payment)<tr><td class="label">{{ $payment->is_deposit ? 'Kept as balance' : 'Paid' }}</td><td class="r"><span class="badge">{{ strtoupper($payment->method) }}</span> {{ money($payment->amount) }}</td></tr>@endforeach
    @if($sale->change_given)
      <tr><td class="label">Tendered</td><td class="r">{{ money($sale->amount_tendered) }}</td></tr>
      <tr><td class="label">Change</td><td class="r">{{ money($sale->change_given) }}</td></tr>
    @endif
    @if($sale->returned_total)
      <tr><td class="label">Less returns</td><td class="r">-{{ money($sale->returned_total) }}</td></tr>
      <tr class="total"><td>NET TOTAL</td><td class="r">{{ money($sale->netTotal()) }}</td></tr>
    @endif
    @if($sale->credit && ! $sale->isRefunded() && $sale->status !== 'cancelled')
      <tr class="total"><td>BALANCE OWED</td><td class="r">{{ money($sale->credit->outstanding()) }}</td></tr>
      <tr><td class="label">Due</td><td class="r">{{ fmt_date($sale->credit->due_date->toDateString().' 12:00') }}</td></tr>
    @endif
  </table>
  @if($sale->note)<div class="note"><b>Note</b><br>{{ $sale->note }}</div>@endif
  @if($cfg['payment_instructions'])<div class="note">{!! nl2br(e($cfg['payment_instructions'])) !!}</div>@endif
  <div class="foot">@if($cfg['receipt_footer']){!! nl2br(e($cfg['receipt_footer'])) !!}@else<b>Thank you!</b>@endif</div>
</div>

<div id="doc-end" style="height:1px"></div>
@if($isNew && $cfg['receipt_auto_print'] && ! $pdf)<script>window.addEventListener('load', function () { window.print(); });</script>@endif
</body>
</html>
