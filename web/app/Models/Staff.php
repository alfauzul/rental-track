<?php

namespace App\Models;

use App\Support\Access;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A person who can sign in. Sign-in is by emailed link only, so there is no password.
 *
 * @property int $id
 * @property string $name
 * @property string|null $email
 * @property string $role
 * @property bool $active
 */
class Staff extends Authenticatable
{
    protected $table = 'staff';

    public $timestamps = false;

    protected $fillable = ['name', 'email', 'phone', 'role', 'supervisor', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'last_login_at' => 'datetime'];
    }

    /** The staff table has no remember-me column; sessions are long-lived instead. */
    public function getRememberTokenName()
    {
        return '';
    }

    public function overrides(): HasMany
    {
        return $this->hasMany(StaffAccess::class, 'staff_id');
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /** @return array<string, string> module key => none|view|edit */
    public function access(): array
    {
        return Access::levelsFor($this);
    }

    public function initials(): string
    {
        $parts = preg_split('/\s+/', trim($this->name), -1, PREG_SPLIT_NO_EMPTY);

        return strtoupper(implode('', array_map(fn ($p) => mb_substr($p, 0, 1), array_slice($parts, 0, 2))));
    }
}
