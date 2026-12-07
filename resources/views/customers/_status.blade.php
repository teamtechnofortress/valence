@if($customer->isBlocked())<span class="badge bad">Blocked</span>
@elseif($owes)<span class="badge plan">Credit</span>
@else<span class="badge ok">Active</span>@endif
