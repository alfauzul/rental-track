<?php

namespace App\Models;

use App\Support\Access;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

/**
 * A person who can sign in with their email and password.
 * First sign-in: "Forgot your password?" emails a link to set one. An admin can also give a
 * temporary password, which the person must change at first sign-in.
 *
 * @property int $id
 * @property string $name
 * @property string|null $email
 * @property string $role
 * @property bool $active
 */
class Staff extends Authenticatable
{
    use Notifiable;

    protected $table = 'staff';

    public $timestamps = false;

    private ?string $photoRef = null;

    protected $fillable = ['name', 'email', 'phone', 'role', 'supervisor', 'active'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'must_change_password' => 'boolean',
            'notify_enabled' => 'boolean',
            'last_login_at' => 'datetime',
            'last_active_at' => 'datetime',
            'online_until' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function overrides(): HasMany
    {
        return $this->hasMany(StaffAccess::class, 'staff_id');
    }

    /** People to pick for service work, plus anyone already picked who has since left. "Who helped" shows only the Service role of these (helpers-pick). */
    public static function serviceTeam(array $also = []): \Illuminate\Support\Collection
    {
        return self::where(fn ($q) => $q->where('active', true)->whereIn('role', ['service', 'admin']))->orWhereIn('id', $also)
            ->orderBy('name')->get(['id', 'name', 'role', 'active']);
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

    /** Own profile photo (the HR one), for the signed-in person's pages; null when there is none. */
    public function photoUrl(): ?string
    {
        $this->photoRef ??= (string) DB::table('hr_profiles')->where('staff_id', $this->id)->value('photo');

        return $this->photoRef !== '' ? route('profile.photo', ['v' => substr(md5($this->photoRef), 0, 8)]) : null;
    }

    public function initials(): string
    {
        $parts = preg_split('/\s+/', trim($this->name), -1, PREG_SPLIT_NO_EMPTY);

        return strtoupper(implode('', array_map(fn ($p) => mb_substr($p, 0, 1), array_slice($parts, 0, 2))));
    }
}
