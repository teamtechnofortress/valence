<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use BelongsToBusiness, Notifiable, SoftDeletes;

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = [
        'password' => 'hashed',
        'email_verified_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'date_of_birth' => 'date',
    ];

    private ?array $permissionCache = null;

    protected static function booted(): void
    {
        // A new password signs every phone out.
        static::updated(function (User $user): void {
            if ($user->wasChanged('password')) {
                ApiToken::where('user_id', $user->id)->delete();
            }
        });
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class)->withoutGlobalScope('business');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isOwner(): bool
    {
        return (bool) $this->role?->is_owner;
    }

    /** @return string[] */
    public function permissions(): array
    {
        return $this->permissionCache ??= $this->role?->permissionKeys() ?? [];
    }

    /** Server-side permission check. Owner always passes (cannot be restricted). */
    public function hasPermission(string $permission): bool
    {
        return $this->isOwner() || in_array($permission, $this->permissions(), true);
    }

    /**
     * Whether this user may change or remove that member. Only the owner touches the owner, and
     * nobody manages someone holding permissions they lack: resetting a password would hand them over.
     */
    public function mayManage(User $member): bool
    {
        return match (true) {
            $this->isOwner(), $this->id === $member->id => true,
            $member->isOwner() => false,
            default => ! array_diff($member->role->permissionKeys(), $this->permissions()),
        };
    }

    /** The business's single store (this build has one store per business). */
    public function store(): ?Store
    {
        return Store::withoutGlobalScope('business')->where('business_id', $this->business_id)->first();
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at && $this->last_seen_at->gt(now()->subMinutes(config('wholesale.online_window_minutes')));
    }

    /** "BusinessCode_name" username, unique (spec Section 3). */
    public static function makeUsername(string $businessCode, string $name): string
    {
        $slug = preg_replace('/[^a-z0-9]+/', '', strtolower($name)) ?: 'user';
        $base = $businessCode.'_'.$slug;
        $candidate = $base;
        $i = 1;
        while (static::withoutGlobalScope('business')->withTrashed()->where('username', $candidate)->exists()) {
            $candidate = $base.(++$i);
        }

        return $candidate;
    }
}
