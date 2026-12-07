<div class="card" style="overflow-x:auto">
  <h2>Transactions</h2>
  <table>
    <thead><tr><th>Sale ID</th><th>Time</th><th>Staff</th><th>Method</th><th class="right">Amount</th></tr></thead>
    <tbody>
    @forelse($entries as $entry)
      <tr>
        <td>
          @if($entry->sale)
            @can('sales.view')<a href="{{ route('sales.show', $entry->sale) }}">{{ $entry->sale->number }}</a>@else{{ $entry->sale->number }}@endcan
            @if($entry->type === 'refund') <span class="badge bad">Refund</span>@endif
            @if($entry->type === 'debt_payment') <span class="badge ok">Debt payment</span>@endif
          @else
            <b>{{ \App\Models\RegisterEntry::TYPES[$entry->type] }}</b><div class="muted small">{{ $entry->note }}</div>
          @endif
        </td>
        <td>{{ fmt_datetime($entry->created_at) }}</td>
        <td>{{ $entry->user->name }}</td>
        <td>{{ $entry->method }}</td>
        <td class="right">{{ money($entry->amount) }}</td>
      </tr>
    @empty
      <tr><td colspan="5" class="muted" style="text-align:center;padding:24px">No transactions yet.</td></tr>
    @endforelse
    </tbody>
  </table>
</div>
