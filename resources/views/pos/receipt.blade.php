@php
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
    @page { size: {{ $width }}mm auto; margin: 0; }
    * { box-sizing: border-box; }
    body { margin: 0; background: #eef0f4; font: {{ $size }}/1.4 {{ $cfg['receipt_style'] === 'classic' ? '"Courier New",monospace' : 'system-ui,Arial,sans-serif' }}; color: #000; }
    .receipt { width: {{ $width }}mm; margin: 16px auto; background: #fff; padding: 4mm {{ $margin }}mm; overflow-wrap: anywhere; }
    h1 { font-size: 1.25em; margin: 0; } .c { text-align: center; }
    hr { border: 0; border-top: 1px dashed #000; margin: 6px 0; }
    table { width: 100%; border-collapse: collapse; } td { vertical-align: top; padding: 1px 0; } td.r { text-align: right; white-space: nowrap; padding-left: 6px; }
    .total td { font-weight: 700; font-size: 1.15em; }
    .tools { max-width: 420px; margin: 16px auto; display: flex; gap: 8px; justify-content: center; flex-wrap: wrap; font-family: system-ui, sans-serif; }
    .tools a, .tools button { font: inherit; padding: 9px 16px; border-radius: 7px; border: 1px solid #cfd4e0; background: #fff; color: #1d2433; text-decoration: none; cursor: pointer; }
    .tools button { background: #ff4d00; border-color: #ff4d00; color: #fff; }
    .toast { max-width: 420px; margin: 16px auto 0; padding: 10px 14px; border-radius: 8px; background: #e8f7ee; color: #12663a; text-align: center; font-family: system-ui, sans-serif; }
    @media print { body { background: #fff; } .receipt { margin: 0; } .tools, .toast { display: none; } }
  </style>
</head>
<body>
@if($isNew)<div class="toast" role="status">New sale of {{ money($sale->total) }} at {{ $sale->store?->name }}</div>@endif
<div class="tools">
  <button type="button" onclick="window.print()">Print receipt</button>
  @can('sales.create')<a href="{{ route('sales.create') }}">New Sale</a>@endcan
  @can('sales.complete')<a href="{{ route('sales.waiting') }}">Saved Sales</a>@endcan
</div>

<div class="receipt">
  <div class="c">
    <h1>{{ $business->name }}</h1>
    @if($sale->store?->address)<div>{{ $sale->store->address }}</div>@endif
    @if($sale->store?->phone ?? $business->phone)<div>{{ $sale->store?->phone ?? $business->phone }}</div>@endif
    @if($cfg['tax_id'])<div>TIN: {{ $cfg['tax_id'] }}</div>@endif
    @if($cfg['receipt_header'])<div>{!! nl2br(e($cfg['receipt_header'])) !!}</div>@endif
  </div>
  <hr>
  @if($sale->isRefunded())<div class="c"><b>*** REFUNDED {{ fmt_date($sale->refund->refunded_at) }} — {{ money($sale->refund->amount) }} returned ***</b></div>@endif
  @if($sale->status === 'cancelled')<div class="c"><b>*** CANCELLED ***</b></div>@endif
  @foreach($sale->returns->where('value', '>', 0) as $return)
    <div class="c"><b>{{ $return->number }}: {{ money($return->value) }} returned {{ fmt_date($return->returned_at) }}</b></div>
  @endforeach
  <div>{{ $sale->number }}</div>
  <div>{{ fmt_datetime($sale->sold_at) }}</div>
  <div>Served by {{ $sale->user->name }}</div>
  @if($cfg['receipt_show_customer'])
    <div>{{ $sale->customer?->isSalesman() ? 'Salesman' : 'Customer' }}: {{ $sale->customer?->name ?? 'Walk-in Customer' }}@if($sale->customer?->phone) · {{ $sale->customer->phone }}@endif</div>
    @if($sale->customer)
      @foreach($customerFields as $field)
        @if(($sale->customer->custom[$field->id] ?? null) !== null)<div>{{ $field->label }}: {{ $field->display($sale->customer->custom[$field->id]) }}</div>@endif
      @endforeach
    @endif
  @endif
  <hr>
  <table>
    @foreach($sale->items as $item)
      <tr><td colspan="2">{{ $item->name }}</td></tr>
      <tr><td>{{ $qty($item->quantity) }}{{ $item->bulk_unit ? ' '.$item->bulk_unit.' of '.$item->units_per_bulk : '' }} × {{ money($item->unit_price) }}</td><td class="r">{{ money($item->line_total) }}</td></tr>
    @endforeach
  </table>
  <hr>
  <table>
    <tr><td>Total items</td><td class="r">{{ $qty(number_format($sale->items->sum('quantity'), 3, '.', '')) }}</td></tr>
    <tr><td>Subtotal</td><td class="r">{{ money($sale->subtotal) }}</td></tr>
    @if($sale->discount)<tr><td>Discount</td><td class="r">-{{ money($sale->discount) }}</td></tr>@endif
    @if($cfg['show_tax_on_receipt'] && $sale->tax)
      <tr><td>{{ $sale->tax_name }} {{ $qty($sale->tax_rate) }}%{{ $sale->tax_mode === 'inclusive' ? ' (included)' : '' }}</td><td class="r">{{ money($sale->tax) }}</td></tr>
    @endif
    <tr class="total"><td>TOTAL</td><td class="r">{{ money($sale->total) }}</td></tr>
    @foreach($sale->payments as $payment)<tr><td>Paid — {{ $payment->method }}</td><td class="r">{{ money($payment->amount) }}</td></tr>@endforeach
    @if($sale->change_given)
      <tr><td>Tendered</td><td class="r">{{ money($sale->amount_tendered) }}</td></tr>
      <tr><td>Change</td><td class="r">{{ money($sale->change_given) }}</td></tr>
    @endif
    @if($sale->returned_total)
      <tr><td>Less returns</td><td class="r">-{{ money($sale->returned_total) }}</td></tr>
      <tr class="total"><td>NET TOTAL</td><td class="r">{{ money($sale->netTotal()) }}</td></tr>
    @endif
    @if($sale->credit && ! $sale->isRefunded() && $sale->status !== 'cancelled')
      <tr class="total"><td>BALANCE OWED</td><td class="r">{{ money($sale->credit->outstanding()) }}</td></tr>
      <tr><td>Due</td><td class="r">{{ fmt_date($sale->credit->due_date->toDateString().' 12:00') }}</td></tr>
    @endif
  </table>
  @if($sale->note)<hr><div>{{ $sale->note }}</div>@endif
  @if($cfg['payment_instructions'])<hr><div>{!! nl2br(e($cfg['payment_instructions'])) !!}</div>@endif
  @if($cfg['receipt_footer'])<hr><div class="c">{!! nl2br(e($cfg['receipt_footer'])) !!}</div>@endif
</div>

@if($isNew && $cfg['receipt_auto_print'])<script>window.addEventListener('load', function () { window.print(); });</script>@endif
</body>
</html>
