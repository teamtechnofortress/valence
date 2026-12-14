@php $pdf = $pdf ?? false; @endphp
<!doctype html>
<html lang="{{ config('wholesale.html_lang') }}">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>@yield('title')</title>
  <style>
    @page { size: A4; margin: 14mm; }
    * { box-sizing: border-box; }
    body { margin: 0; background: #eef0f4; font: 13px/1.5 system-ui, Arial, sans-serif; color: #111; }
    .sheet { max-width: 794px; margin: 16px auto; background: #fff; padding: 32px; overflow-wrap: anywhere; }
    .head { display: flex; justify-content: space-between; gap: 24px; flex-wrap: wrap; }
    h1 { margin: 0; font-size: 22px; } h2 { margin: 0; font-size: 18px; text-transform: uppercase; letter-spacing: .04em; }
    table { width: 100%; border-collapse: collapse; margin-top: 18px; }
    th, td { text-align: left; padding: 6px 8px; border-bottom: 1px solid #ddd; vertical-align: top; }
    table.pur-items th { white-space: nowrap; padding: 6px 4px; font-size: 10px; } table.pur-items td { padding: 6px 4px; font-size: 12px; overflow-wrap: normal; word-break: normal; } table.pur-items td:first-child { min-width: 130px; } table.pur-items td.right, table.pur-items td:nth-child(7) { white-space: nowrap; }
    th { border-bottom: 2px solid #111; font-size: 11px; text-transform: uppercase; }
    .right { text-align: right; white-space: nowrap; } .muted { color: #555; } .small { font-size: 11px; }
    .logo { display: block; max-height: 90px; max-width: 240px; margin-bottom: 8px; }
    .stamp { margin-top: 16px; border: 2px solid #b00020; color: #b00020; padding: 6px; text-align: center; font-weight: 700; }
    .pay-to { margin-top: 24px; break-inside: avoid; } .pay-to table { margin-top: 6px; }
    .sign { display: flex; gap: 40px; margin-top: 48px; } .sign div { flex: 1; border-top: 1px solid #111; padding-top: 4px; }
    footer { margin-top: 24px; border-top: 1px solid #ddd; padding-top: 10px; white-space: pre-line; }
    .tools { max-width: 794px; margin: 16px auto 0; display: flex; gap: 8px; justify-content: flex-end; }
    .tools a, .tools button { font: inherit; padding: 8px 14px; border-radius: 7px; border: 1px solid #cfd4e0; background: #fff; color: #1d2433; text-decoration: none; cursor: pointer; }
    .tools button { background: #ff4d00; border-color: #ff4d00; color: #fff; }
    @media print { body { background: #fff; } .sheet { margin: 0; padding: 0; max-width: none; } .tools { display: none; } }
    @if($pdf)
    /* Turned into a PDF: no flexbox here, and a font that has the Naira sign. */
    @page { margin: 12mm; }
    body { background: #fff; font: 11px/1.45 'DejaVu Sans', sans-serif; }
    .sheet { margin: 0; padding: 0; max-width: none; }
    h1 { font-size: 20px; } h2 { font-size: 16px; }
    .head-t { margin-top: 0; } .head-t td { border: 0; padding: 0; vertical-align: top; }
    .sign { margin-top: 40px; } .sign div { display: inline-block; width: 45%; margin-right: 4%; border-top: 1px solid #111; padding-top: 4px; }
    @endif
  </style>
</head>
<body>
@unless($pdf)<div class="tools"><a href="@yield('back')">Back</a><button type="button" onclick="window.print()">Print / Save as PDF</button></div>@endunless
<div class="sheet">
  @if($pdf)<table class="head-t"><tr><td>@else<div class="head">
    <div>@endif
      @if($logo = ($pdf ? $business->logoData() : $business->logoUrl()))<img class="logo" src="{{ $logo }}" alt="{{ $business->name }}">@endif
      <h1>{{ $business->name }}</h1>
      @if($invoice->store?->name && mb_strtolower(trim($invoice->store->name)) !== mb_strtolower(trim($business->name)))<div>{{ $invoice->store->name }}</div>@endif
      @if($invoice->store?->address)<div>{{ $invoice->store->address }}</div>@endif
      @if($invoice->store?->phone ?? $business->phone)<div>{{ $invoice->store?->phone ?? $business->phone }}</div>@endif
      @if($business->email)<div>{{ $business->email }}</div>@endif
      @yield('business-extra')
    @if($pdf)</td><td class="right">@yield('meta')</td></tr></table>@else</div>
    <div class="right">@yield('meta')</div>
  </div>@endif
  @yield('body')
</div>
</body>
</html>
