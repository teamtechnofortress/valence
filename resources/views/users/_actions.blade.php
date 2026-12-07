@php $me = auth()->user(); $manageable = $me->mayManage($u); @endphp
@if($u->id === $me->id || $me->hasPermission('dashboard.view_all_team'))<a class="btn sm" href="{{ route('users.transactions', $u) }}">Transactions</a>@endif
@if($manageable)@can('team.edit')<a class="btn sm" href="{{ route('users.edit', $u) }}">Edit</a>@endcan @endif
@if($manageable && ! $u->isOwner() && $u->id !== $me->id)@can('team.delete')<form method="POST" action="{{ route('users.destroy', $u) }}" style="display:inline" onsubmit="return confirm('Remove this team member?')">@csrf @method('DELETE')<button class="btn sm danger">Delete</button></form>@endcan @endif
