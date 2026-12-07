<div class="tabs">
  <a class="tab {{ ($tab ?? '') === 'customers' ? 'active' : '' }}" href="{{ route('customers.index') }}">Customers</a>
  <a class="tab {{ ($tab ?? '') === 'groups' ? 'active' : '' }}" href="{{ route('customers.groups') }}">Groups</a>
  <a class="tab {{ ($tab ?? '') === 'all' ? 'active' : '' }}" href="{{ route('customers.index', ['tab' => 'all']) }}">All Customers</a>
</div>
