{{-- The delivery card on a sale or invoice page. Needs $sale. --}}
@can('deliveries.view')
  @php $delivery = $sale->delivery; $canAdd = ! $delivery && $sale->status === 'completed' && $sale->source !== 'import' && auth()->user()->hasPermission('deliveries.manage'); @endphp
  @if($delivery || $canAdd)
  <div class="card" style="max-width:620px">
    <h2>Delivery</h2>
    @if($delivery)
      @include('deliveries._panel', ['delivery' => $delivery->setRelation('sale', $sale)])
      <p class="help"><a href="{{ route('deliveries.show', $delivery) }}">Date, address and history →</a></p>
    @else
      <p class="muted">Not on the deliveries list.</p>
      <a class="btn" href="{{ route('deliveries.create', ['sale' => $sale->id]) }}">Add Delivery</a>
    @endif
  </div>
  @endif
@endcan
