<div class="tabs">
  <a class="tab {{ ($tab ?? '') === 'salesmen' ? 'active' : '' }}" href="{{ route('customers.index') }}">Salesmen</a>
  <a class="tab {{ ($tab ?? '') === 'customers' ? 'active' : '' }}" href="{{ route('customers.index', ['tab' => 'customers']) }}">Customers</a>
  <a class="tab {{ ($tab ?? '') === 'groups' ? 'active' : '' }}" href="{{ route('customers.groups') }}">Groups</a>
</div>
