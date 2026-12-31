<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A report a member of staff made officially: what happened, who was told, what was done. */
class Escalation extends Model
{
    use BelongsToBusiness;

    public const CATEGORIES = [
        'stock' => 'Missing Stock / Loss',
        'incident' => 'Incident / Accident',
        'safety' => 'Safety Concern',
        'staff' => 'Staff Issue',
        'customer' => 'Customer Complaint',
        'maintenance' => 'Maintenance / Equipment',
        'other' => 'Other',
    ];

    public const PRIORITIES = [
        'low' => 'Low — for information only',
        'medium' => 'Medium — needs attention soon',
        'high' => 'High — needs attention today',
        'urgent' => 'Urgent — needs immediate attention',
    ];

    public const STATUSES = ['new' => 'New', 'in_review' => 'In Review', 'in_progress' => 'In Progress', 'resolved' => 'Resolved'];

    public const LOCATIONS = ['Warehouse', 'Sales / Shop floor', 'Office / Accounts', 'Delivery / On the road', 'Other'];

    protected $guarded = [];

    protected $casts = ['incident_date' => 'date', 'files' => 'array', 'owner_only' => 'boolean', 'resolved_at' => 'datetime'];

    public function priorityWord(): string
    {
        return ucfirst($this->priority);
    }

    /** @return string badge class */
    public function priorityTone(): string
    {
        return ['urgent' => 'bad', 'high' => 'plan', 'medium' => 'off', 'low' => 'ok'][$this->priority] ?? 'off';
    }

    /** What this person may read: the Owner everything, a reviewer all but Owner-only reports, anyone else their own. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isOwner()) {
            return $query;
        }
        if ($user->hasPermission('escalations.manage')) {
            return $query->where(fn ($q) => $q->where('owner_only', false)->orWhere('user_id', $user->id));
        }

        return $query->where(fn ($q) => $q->where('user_id', $user->id)->orWhere('assigned_to', $user->id));
    }

    /** Reports nobody has taken up yet, for the badge in the menu. */
    public static function waitingFor(User $user): int
    {
        if (! $user->isOwner() && ! $user->hasPermission('escalations.manage')) {
            return 0;
        }

        return static::visibleTo($user)->where('status', 'new')->count();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to')->withTrashed();
    }

    public function events(): HasMany
    {
        return $this->hasMany(EscalationEvent::class)->orderBy('id');
    }
}
