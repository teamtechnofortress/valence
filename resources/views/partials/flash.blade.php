@if(session('success'))<div class="banner success">{{ session('success') }}</div>@endif
@if(session('error'))<div class="banner error">{{ session('error') }}</div>@endif
@if($errors->any() && !isset($hideErrors))
  <div class="banner error"><ul style="margin:0;padding-left:18px">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
@endif
