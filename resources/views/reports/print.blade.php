<!doctype html>
<html lang="{{ config('wholesale.html_lang') }}">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>{{ $title }} — {{ $period }}</title>
  <style>
    @page { size: A4 {{ $wide ? 'landscape' : 'portrait' }}; margin: 12mm; }
    body { margin: 0; font-family: 'DejaVu Sans', Arial, sans-serif; font-size: {{ $dense ? 8.5 : 11 }}px; line-height: 1.4; color: #111; }
    h1 { margin: 0; font-size: 18px; } h2 { margin: 18px 0 4px; font-size: 13px; }
    table { width: 100%; border-collapse: collapse; }
    th, td { text-align: left; padding: 4px 6px; border-bottom: 1px solid #ddd; vertical-align: top; }
    th { border-bottom: 1.5px solid #111; font-size: {{ $dense ? 8 : 10 }}px; text-transform: uppercase; }
    .right { text-align: right; white-space: nowrap; } .muted { color: #555; }
    tr { page-break-inside: avoid; }
    .foot td { border-top: 1.5px solid #111; }
    .tools { text-align: right; margin-bottom: 12px; }
    .tools button { font: inherit; padding: 8px 14px; border-radius: 7px; border: 1px solid #ff4d00; background: #ff4d00; color: #fff; cursor: pointer; }
    @unless($pdf) @media screen { body { max-width: {{ $wide ? 1100 : 800 }}px; margin: 16px auto; padding: 0 12px; } .scroll { overflow-x: auto; } } @endunless
    @media print { .tools { display: none; } }
  </style>
</head>
<body>
  @unless($pdf)<div class="tools"><button type="button" onclick="window.print()">Print</button></div>@endunless
  <h1>{{ $business->name }}</h1>
  <div><b>{{ $title }}</b></div>
  <div class="muted">{{ $period }}@if($ownOnly) · own sales only @endif · printed {{ fmt_datetime(now()) }}</div>
  @foreach($notes as $note)<p class="muted">{{ $note }}</p>@endforeach

  <h2>Summary</h2>
  <table><tbody>
    @foreach($cards as $card)
      <tr><td>{{ $card['label'] }}@if($card['note'])<span class="muted"> — {{ $card['note'] }}</span>@endif</td>
        <td class="right"><b>@include('reports._value', ['value' => $card['value'], 'type' => $card['type']])</b></td></tr>
    @endforeach
  </tbody></table>

  @foreach($tables as $table)
    @continue($table['excelOnly'])
    {{-- A short table stays on one page with its heading. --}}
    <div @if(count($table['rows']) <= 20) style="page-break-inside: avoid" @endif>
      <h2>{{ $table['title'] }}</h2>
      <div class="scroll">@include('reports._table')</div>
    </div>
  @endforeach
</body>
</html>
