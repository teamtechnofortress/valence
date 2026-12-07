<div class="tabs">
  <a class="tab {{ request()->routeIs('registers.index') ? 'active' : '' }}" href="{{ route('registers.index') }}">Current Register</a>
  <a class="tab {{ request()->routeIs('registers.history', 'registers.show') ? 'active' : '' }}" href="{{ route('registers.history') }}">Register History</a>
</div>
