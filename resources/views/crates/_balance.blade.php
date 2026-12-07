@if($balance === 0)<span class="badge ok">Settled</span>
@elseif($balance > 0)<b>{{ number_format($balance) }}</b>
@else<span class="badge plan">{{ number_format(-$balance) }} extra with us</span>@endif
