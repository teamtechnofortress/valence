@php $types = array_values($table['columns']); @endphp
<table data-table="{{ \Illuminate\Support\Str::slug($table['title']) }}">
  <thead><tr>@foreach($table['columns'] as $label => $type)<th @class(['right' => $type !== 'text'])>{{ $label }}</th>@endforeach</tr></thead>
  <tbody>
  @forelse($table['rows'] as $row)
    <tr>@foreach($row as $i => $value)<td @class(['right' => $types[$i] !== 'text'])>@include('reports._value', ['type' => $types[$i]])</td>@endforeach</tr>
  @empty
    <tr><td colspan="{{ count($types) }}" class="muted">{{ $table['empty'] }}</td></tr>
  @endforelse
  @if($table['foot'])
    <tr class="foot">@foreach($table['foot'] as $i => $value)<td @class(['right' => $types[$i] !== 'text'])><b>@include('reports._value', ['type' => $types[$i]])</b></td>@endforeach</tr>
  @endif
  </tbody>
</table>
