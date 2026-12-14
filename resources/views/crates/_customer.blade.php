{{-- Crate balance and ledger on the customer record. --}}
<div class="card table-scroll">
  <h2>Empty crates</h2>
  <table>
    <thead><tr><th>Crate type</th><th class="right">Out</th><th class="right">Returned</th><th class="right">Damaged</th><th class="right">Balance owed</th></tr></thead>
    <tbody>
    @forelse($crateRows as $row)
      <tr><td>{{ $row->crateType->name }}</td><td class="right">{{ number_format($row->total_out) }}</td><td class="right">{{ number_format($row->total_returned) }}</td>
        <td class="right">{{ number_format($row->total_damaged) }}</td><td class="right" data-figure="crates">@include('crates._balance', ['balance' => (int) $row->balance])</td></tr>
    @empty
      <tr><td colspan="5" class="muted" style="text-align:center;padding:20px">No crates have gone out to them.</td></tr>
    @endforelse
    </tbody>
  </table>
  @if(auth()->user()->hasPermission('crates.manage') && $crateRows->contains(fn ($r) => $r->balance > 0))
    <div class="actions"><a class="btn" href="{{ route('crates.return', ['customer' => $customer->id]) }}">Record a Return</a></div>
  @endif
  @if($crateEntries->isNotEmpty())
  <h3 class="form-section">Crate movements</h3>
  <table>
    <thead><tr><th>Date</th><th>What happened</th><th>Crate type</th><th class="right">Out</th><th class="right">Returned</th><th class="right">Damaged</th><th>Recorded by</th>@if(auth()->user()->isOwner())<th></th>@endif</tr></thead>
    <tbody>
    @foreach($crateEntries as $entry)
      <tr>
        <td>{{ fmt_date($entry->entry_date.' 12:00') }}</td>
        <td>{{ $entry->what() }}
          @if($entry->sale)<div class="small muted">@can('sales.view')<a href="{{ route('sales.show', $entry->sale_id) }}">{{ $entry->sale->number }}</a>@else{{ $entry->sale->number }}@endcan{{ $entry->saleReturn ? ' · '.$entry->saleReturn->number : '' }}</div>@endif
          @if($entry->note)<div class="small muted">{{ $entry->note }}</div>@endif</td>
        <td>{{ $entry->crateType->name }}</td>
        <td class="right">{{ $entry->crates_out ?: '' }}</td>
        <td class="right">{{ $entry->crates_returned ?: '' }}</td>
        <td class="right">{{ $entry->crates_damaged ?: '' }}</td>
        <td>{{ $entry->user->name }}</td>
        @if(auth()->user()->isOwner())<td>@unless($entry->sale_id)<form method="POST" action="{{ route('crates.entries.destroy', $entry) }}" onsubmit="return confirm('Delete this crate record?')">@csrf @method('DELETE')<button class="btn sm danger">Delete</button></form>@endunless</td>@endif
      </tr>
    @endforeach
    </tbody>
  </table>
  @if($crateEntries->count() === 100)<p class="help">The latest 100 movements. The balances above include everything.</p>@endif
  @endif
</div>
