<?php

namespace App\Models;

use App\Support\Permissions;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    /**
     * @var array<int, string>|null
     */
    private ?array $permissionCache = null;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'is_active',
        'manual_time_allowed',
        'timezone',
        'office_windows',
        'idle_threshold_minutes',
        'stop_after_minutes',
        'asor_namaz_minutes',
        'johor_namaz_minutes',
        'maghrib_namaz_minutes',
        'toilet_minutes',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'api_token_hash',
        'api_device_id',
        'api_device_name',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'manual_time_allowed' => 'boolean',
            'office_windows' => 'array',
            'idle_threshold_minutes' => 'integer',
            'stop_after_minutes' => 'integer',
            'asor_namaz_minutes' => 'integer',
            'johor_namaz_minutes' => 'integer',
            'maghrib_namaz_minutes' => 'integer',
            'toilet_minutes' => 'integer',
        ];
    }

    public function workSessions(): HasMany
    {
        return $this->hasMany(WorkSession::class);
    }

    public function activityMinutes(): HasMany
    {
        return $this->hasMany(ActivityMinute::class);
    }

    public function breakSessions(): HasMany
    {
        return $this->hasMany(BreakSession::class);
    }

    public function screenshots(): HasMany
    {
        return $this->hasMany(Screenshot::class);
    }

    public function doorOpenings(): HasMany
    {
        return $this->hasMany(DoorOpening::class);
    }

    public function manualTimes(): HasMany
    {
        return $this->hasMany(ManualTime::class);
    }

    public function roleDefinition(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role', 'slug');
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isManager(): bool
    {
        return $this->role === 'manager';
    }

    public function isStaff(): bool
    {
        return $this->role === 'staff';
    }

    /**
     * Roles whose members appear in time reports and use the desktop tracker.
     */
    public function isTracked(): bool
    {
        return in_array($this->role, Role::trackedSlugs(), true);
    }

    /**
     * @return array<int, string>
     */
    public function permissionKeys(): array
    {
        if ($this->isAdmin()) {
            return Permissions::all();
        }

        if ($this->permissionCache === null) {
            $role = Role::query()->where('slug', $this->role)->first();
            $this->permissionCache = $role?->permissions ?? [];
        }

        return $this->permissionCache;
    }

    public function hasPermission(string $permission): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        return in_array($permission, $this->permissionKeys(), true);
    }

    /**
     * @param array<int, string> $permissions
     */
    public function hasAnyPermission(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A per-user override (allow or block) wins over the role permission.
     * Admins can always add manual time.
     */
    public function canAddManualTime(): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        if ($this->manual_time_allowed !== null) {
            return (bool) $this->manual_time_allowed;
        }

        return $this->hasPermission('manual_time.add');
    }

    public function issueApiToken(?string $deviceId = null, ?string $deviceName = null): string
    {
        $token = Str::random(80);
        $this->forceFill([
            'api_token_hash' => hash('sha256', $token),
            'api_device_id' => $deviceId,
            'api_device_name' => $deviceName,
        ])->save();

        return $token;
    }

    public function revokeApiToken(): void
    {
        $this->forceFill([
            'api_token_hash' => null,
            'api_device_id' => null,
            'api_device_name' => null,
        ])->save();
    }
}
