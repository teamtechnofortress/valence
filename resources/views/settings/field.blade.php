@php $name = $key; $old = old($key); @endphp
@switch($f['type'])
  @case('bool')
    <label class="inline"><input type="checkbox" name="{{ $name }}" value="1" @checked(old($name, $value))> {{ $f['label'] }}</label>@break
  @case('int')
    <label for="{{ $name }}">{{ $f['label'] }}</label><input type="number" id="{{ $name }}" name="{{ $name }}" min="{{ $f['min'] ?? 0 }}" value="{{ old($name, $value) }}">@break
  @case('money')
    <label for="{{ $name }}">{{ $f['label'] }}</label><input type="text" inputmode="decimal" id="{{ $name }}" name="{{ $name }}" value="{{ old($name, \App\Support\Money::toInput($value)) }}"><div class="help">Shown as {{ money($value) }}</div>@break
  @case('select')
    <label for="{{ $name }}">{{ $f['label'] }}</label>
    <select id="{{ $name }}" name="{{ $name }}">@foreach($f['options'] as $ov => $ol)<option value="{{ $ov }}" @selected(old($name,$value)==$ov)>{{ $ol }}</option>@endforeach</select>@break
  @case('text')
    <label for="{{ $name }}">{{ $f['label'] }}</label><textarea id="{{ $name }}" name="{{ $name }}" rows="3">{{ old($name,$value) }}</textarea>@break
  @case('list')
    @if(($f['options_from'] ?? null) === 'payment_methods')
      <label>{{ $f['label'] }}</label>
      @php $all = array_merge(config('wholesale.payment_methods'), app(\App\Services\Settings::class)->get(auth()->user()->business,'custom_payment_methods')); @endphp
      <div class="grid g3">@foreach($all as $pm)<label class="inline"><input type="checkbox" name="{{ $name }}[]" value="{{ $pm }}" @checked(in_array($pm,(array)$value))> {{ $pm }}</label>@endforeach</div>
    @else
      <label for="{{ $name }}">{{ $f['label'] }}</label><textarea id="{{ $name }}" name="{{ $name }}" rows="3">{{ old($name, implode("\n",(array)$value)) }}</textarea>
    @endif @break
  @default
    <label for="{{ $name }}">{{ $f['label'] }}</label><input type="text" id="{{ $name }}" name="{{ $name }}" value="{{ old($name,$value) }}">
@endswitch
