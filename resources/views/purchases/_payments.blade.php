<table>
  <thead><tr><th>Date</th><th>Method</th><th>Reference</th><th>Recorded by</th><th class="right">Amount</th></tr></thead>
  <tbody>
  @forelse($purchase->payments->sortByDesc('id') as $payment)
    <tr><td>{{ fmt_datetime($payment->paid_at) }}</td><td>{{ $payment->method }}{{ $payment->amount < 0 ? ' (money received back)' : '' }}</td><td>{{ $payment->reference ?: '—' }}</td><td>{{ $payment->user->name }}</td><td class="right">{{ money($payment->amount) }}</td></tr>
  @empty
    <tr><td colspan="5" class="muted" style="text-align:center;padding:20px">No payments yet.</td></tr>
  @endforelse
  </tbody>
</table>
