{{-- Donut (default) or full pie of $rows [label, share, amount]. The legend carries names and figures, so colour is never alone. --}}
@php
  $colours = ['#c8102e', '#e8710a', '#2a78d6', '#eda100', '#7a4fc4', '#1b9e77'];
  $pie = $pie ?? false;
  // Radius chosen so that the circumference is 100 (donut) or 50 (pie): a share is then a dash length.
  $r = $pie ? 7.9577 : 15.9155;
  $scale = $pie ? 0.5 : 1;
  $gap = $rows->count() > 1 ? 0.5 * $scale : 0;
  $from = 0;
@endphp
<svg class="circle-chart" viewBox="0 0 42 42" role="img" aria-label="{{ $rows->map(fn ($row) => $row['label'].' '.number_format($row['share'], 0).'%')->implode(', ') }}">
  <g transform="rotate(-90 21 21)">
    @foreach($rows as $i => $row)
      <circle cx="21" cy="21" r="{{ $r }}" fill="none" stroke="{{ $colours[$i % 6] }}" stroke-width="{{ $pie ? 15.9155 : 9 }}"
        stroke-dasharray="{{ max(0.1, round($row['share'] * $scale - $gap, 3)) }} {{ 100 * $scale }}" stroke-dashoffset="{{ -round($from * $scale, 3) }}"><title>{{ $row['label'] }}: {{ money($row['amount']) }} ({{ number_format($row['share'], 0) }}%)</title></circle>
      @php $from += $row['share']; @endphp
    @endforeach
  </g>
</svg>
<ul class="legend">
  @foreach($rows as $i => $row)
    <li title="{{ money($row['amount']) }}"><i style="background:{{ $colours[$i % 6] }}"></i>{{ $row['label'] }} <b>{{ number_format($row['share'], 0) }}%</b></li>
  @endforeach
</ul>
