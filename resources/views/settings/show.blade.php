@extends('layouts.app')
@section('title', $def['label'].' · Settings')
@section('content')
@php $canEdit = auth()->user()->hasPermission('settings.edit'); @endphp
<div class="page-head"><h1>Settings</h1></div>
<div class="settings-layout">
  <nav class="card sub-menu" style="padding:10px;align-self:start">
    <h4>ACCOUNT</h4><a href="{{ route('account.edit') }}">Profile</a><a href="{{ route('account.edit') }}#security">Security</a>
    @foreach($sections as $title => $keys)
      <h4>{{ strtoupper($title) }}</h4>
      @foreach($keys as $k)<a href="{{ route('settings.show',$k) }}" class="{{ $k===$group ? 'active' : '' }}">{{ $groups[$k]['label'] }}</a>@endforeach
    @endforeach
  </nav>
  <div>
    @unless($canEdit || $group === 'drivers')<div class="banner info">You can view these settings but your role cannot change them.</div>@endunless
    <div class="card"><h2>{{ $def['label'] }}</h2>
      @if(!empty($def['help']))<p class="muted">{{ $def['help'] }}</p>@endif

      @if($group === 'business') @include('settings.business')
      @elseif($group === 'discount_limits') @include('settings.discount-limits')
      @elseif($group === 'customer_fields') @include('settings.customer-fields')
      @elseif($group === 'drivers') @include('settings.drivers')
      @else
        @if($group === 'tax') @include('settings.tax-records') @endif
        @if($group === 'crates') @include('settings.crate-types') @endif
        @if(!empty($def['fields']))
          <form method="POST" action="{{ route('settings.update',$group) }}">@csrf @method('PUT')
            <fieldset @disabled(!$canEdit) style="border:0;padding:0;margin:0">
            @foreach($def['fields'] as $key => $f) @include('settings.field', ['key'=>$key,'f'=>$f,'value'=>$values[$key]]) @endforeach
            </fieldset>
            @if($canEdit)<div class="actions"><button class="btn primary">Save</button></div>@endif
          </form>
        @endif
      @endif
    </div>
  </div>
</div>
@endsection
