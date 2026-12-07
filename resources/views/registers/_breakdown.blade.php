<div class="grid g2 breakdown">
  <div class="card">
    <h2>Expected cash</h2>
    <table><tbody>
      <tr><td>Opening float</td><td class="right">{{ $register->opening_float === null ? 'Not entered' : money($register->opening_float) }}</td></tr>
      <tr><td>+ Cash sales</td><td class="right">{{ money($summary['cashSales']) }}</td></tr>
      @if($summary['cashDebts'])<tr><td>+ Cash debt payments</td><td class="right">{{ money($summary['cashDebts']) }}</td></tr>@endif
      @if($summary['cashRefunds'])<tr><td>− Cash refunds</td><td class="right">{{ money($summary['cashRefunds']) }}</td></tr>@endif
      <tr><td>+ Cash paid in</td><td class="right">{{ money($summary['paidIn']) }}</td></tr>
      <tr><td>− Cash paid out</td><td class="right">{{ money($summary['paidOut']) }}</td></tr>
      <tr><td><b>Expected cash</b></td><td class="right"><b data-figure="expected">{{ money($register->expected ?? $summary['expected']) }}</b></td></tr>
    </tbody></table>
  </div>
  <div class="card table-scroll">
    <h2>Sales by payment method</h2>
    <table>
      <thead><tr><th>Method</th><th class="right">Sales</th><th class="right">Debt payments</th><th class="right">Refunds</th><th class="right">Net</th></tr></thead>
      <tbody>
      @forelse($summary['methods'] as $row)
        <tr><td>{{ $row['method'] }}</td><td class="right">{{ money($row['sales']) }}</td><td class="right">{{ money($row['debts']) }}</td><td class="right">{{ money($row['refunds']) }}</td><td class="right">{{ money($row['net']) }}</td></tr>
      @empty
        <tr><td colspan="5" class="muted">No money taken yet.</td></tr>
      @endforelse
      </tbody>
    </table>
    <p class="help">Money actually taken. Unpaid credit and store credit are not money in the register.</p>
  </div>
</div>
