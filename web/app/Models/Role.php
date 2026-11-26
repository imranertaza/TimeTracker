<?php

namespace App\Models;

use App\Support\Permissions;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'is_system',
        'is_tracked',
        'permissions',
    ];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_tracked' => 'boolean',
            'permissions' => 'array',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'role', 'slug');
    }

    public function isAdmin(): bool
    {
        return $this->slug === 'admin';
    }

    public function hasPermission(string $permission): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        return in_array($permission, $this->permissions ?? [], true);
    }

    /**
     * Roles whose members appear in time reports and can use the desktop tracker.
     *
     * @return array<int, string>
     */
    public static function trackedSlugs(): array
    {
        $slugs = static::query()->where('is_tracked', true)->pluck('slug')->all();

        return $slugs !== [] ? $slugs : ['staff'];
    }

    /**
     * @return array<int, string>
     */
    public static function assignableSlugs(): array
    {
        return static::query()
            ->where('slug', '!=', 'admin')
            ->orderBy('name')
            ->pluck('slug')
            ->all();
    }

    public static function defaultsFor(string $slug): array
    {
        return Permissions::defaultsFor($slug);
    }
}
