<?php

namespace App\Models;

use App\Services\Auth\AccessLoader;
use App\Support\Access\AccessGrant;
use App\Support\Access\AccessRules;
use App\Support\Access\AccessScope;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;

/** Akun staf di `public.users`, termasuk email dan hash password untuk login. */
class User extends Authenticatable
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'company_id', 'full_name', 'phone', 'is_active'];

    protected $hidden = ['password'];

    /** @var list<AccessGrant>|null */
    private ?array $loadedGrants = null;

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function isStaffActive(): bool
    {
        return (bool) $this->is_active;
    }

    /** @return list<AccessGrant> */
    public function grants(): array
    {
        return $this->loadedGrants ??= app(AccessLoader::class)->grants($this->id, $this->company_id);
    }

    public function hasPermission(string $permission, ?AccessScope $scope = null): bool
    {
        return AccessRules::hasPermission($this->grants(), $permission, $scope);
    }

    /** @return list<string> */
    public function roleNames(): array
    {
        return array_values(array_unique(array_map(fn (AccessGrant $grant) => $grant->roleName, $this->grants())));
    }
}
