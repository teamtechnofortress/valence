<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Role extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = ['is_system' => 'boolean', 'is_owner' => 'boolean'];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return string[] */
    public function permissionKeys(): array
    {
        if ($this->is_owner) {
            return Permissions::all();
        }

        return DB::table('role_permissions')->where('role_id', $this->id)->pluck('permission')->all();
    }

    public function permissionCount(): int
    {
        return count($this->permissionKeys());
    }

    /** Replace the role's permissions (unknown keys are ignored). */
    public function syncPermissions(array $keys): void
    {
        $keys = array_values(array_unique(array_filter($keys, [Permissions::class, 'exists'])));
        DB::transaction(function () use ($keys) {
            DB::table('role_permissions')->where('role_id', $this->id)->delete();
            DB::table('role_permissions')->insert(array_map(fn ($k) => ['role_id' => $this->id, 'permission' => $k], $keys));
        });
    }
}
