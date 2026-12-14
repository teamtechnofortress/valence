@php
  $pdf = $pdf ?? false;
  $width = (int) $cfg['receipt_paper_width'];
  $margin = max(0, min(10, (int) $cfg['receipt_margin']));
  $qty = fn ($q) => rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.');
@endphp
<!doctype html>
<html lang="{{ config('wholesale.html_lang') }}">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Docket {{ $saved->code }}</title>
  <style>
    @if($pdf)@page { margin: 0; }@else @page { size: {{ $width }}mm auto; margin: 0; }@endif
    * { box-sizing: border-box; }
    body { margin: 0; background: #eef0f4; font: 12.5px/1.4 system-ui,Arial,sans-serif; color: #000; }
    .receipt { width: {{ $width }}mm; margin: 16px auto; background: #fff; padding: 4mm {{ $margin }}mm; overflow-wrap: anywhere; }
    h1 { font-size: 1.25em; margin: 0; } .c { text-align: center; }
    .code { font-size: 1.8em; font-weight: 700; letter-spacing: 1px; }
    hr { border: 0; border-top: 1px dashed #000; margin: 6px 0; }
    table { width: 100%; border-collapse: collapse; } td { vertical-align: top; padding: 1px 0; } td.r { text-align: right; white-space: nowrap; padding-left: 6px; }
    .total td { font-weight: 700; font-size: 1.15em; }
    .tools { display: flex; gap: 8px; justify-content: center; margin: 16px; }
    .tools a, .tools button { font: inherit; padding: 9px 16px; border-radius: 7px; border: 1px solid #cfd4e0; background: #fff; color: #1d2433; text-decoration: none; cursor: pointer; }
    @if($pdf) body { background: #fff; font-family: 'DejaVu Sans', sans-serif; } .receipt { width: auto; margin: 0; } @endif
    @media print { body { background: #fff; } .receipt { margin: 0; } .tools { display: none; } }
  </style>
</head>
<body>
@php $share = app(\App\Services\Slips::class)->docketMessage($saved, $quote, $business->name); @endphp
@unless($pdf)
<div class="tools">
  <button type="button" onclick="window.print()">Print docket</button>
  @include('partials.share', ['pdf' => request()->fullUrlWithQuery(['pdf' => 1]), 'name' => 'Docket '.$saved->code.'.pdf', 'text' => $share, 'phone' => $saved->customer?->phone])
  @can('sales.create')<a href="{{ route('sales.create') }}">Back to till</a>@endcan
  @can('sales.complete')<a href="{{ route('sales.waiting') }}">Saved Sales</a>@endcan
</div>
@endunless

<div class="receipt">
  <div class="c">
    <b>*** DOCKET — NOT A RECEIPT ***</b>
    <h1>{{ $business->name }}</h1>
    @if($store?->address)<div>{{ $store->address }}</div>@endif
    @if($cfg['receipt_header'])<div>{!! nl2br(e($cfg['receipt_header'])) !!}</div>@endif
    <div class="code">{{ $saved->code }}</div>
  </div>
  <hr>
  <div>{{ fmt_datetime($saved->updated_at) }}</div>
  <div>Prepared by {{ $saved->user->name }}</div>
  <div>{{ $saved->customer?->name ?? 'Walk-in Customer' }}</div>
  <hr>
  <table>
    @foreach($quote['lines'] as $line)
      <tr><td colspan="2">{{ $line['name'] }}</td></tr>
      <tr><td>{{ $qty($line['quantity']) }}{{ $line['bulk_unit'] ? ' '.$line['bulk_unit'].' of '.$line['units_per_bulk'] : '' }} × {{ money($line['unit_price']) }}</td><td class="r">{{ money($line['line_total']) }}</td></tr>
    @endforeach
  </table>
  <hr>
  <table>
    <tr><td>Subtotal</td><td class="r">{{ money($quote['subtotal']) }}</td></tr>
    @if($quote['discount'])<tr><td>Discount</td><td class="r">-{{ money($quote['discount']) }}</td></tr>@endif
    @if($quote['tax'])<tr><td>{{ $quote['tax_name'] }}</td><td class="r">{{ money($quote['tax']) }}</td></tr>@endif
    <tr class="total"><td>TO PAY</td><td class="r">{{ money($quote['total']) }}</td></tr>
  </table>
  @if($cfg['payment_instructions'])<hr><div>{!! nl2br(e($cfg['payment_instructions'])) !!}</div>@endif
  <hr>
  <div class="c">Nothing is sold or set aside until this is paid for.</div>
</div>
<div id="doc-end" style="height:1px"></div>
</body>
</html>
