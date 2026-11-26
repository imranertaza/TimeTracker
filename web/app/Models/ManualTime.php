<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ManualTime extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'user_id',
        'work_date',
        'start_time',
        'end_time',
        'duration_seconds',
        'note',
        'status',
        'created_by',
        'reviewed_by',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'duration_seconds' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_REJECTED;
    }

    /**
     * Approved time is locked. Unapprove it first before editing.
     */
    public function isEditable(): bool
    {
        return ! $this->isApproved();
    }

    public function isEditableBy(User $user): bool
    {
        if (! $this->isEditable()) {
            return false;
        }

        if ($user->isAdmin() || $user->hasPermission('manual_time.edit_any')) {
            return true;
        }

        return $this->user_id === $user->id;
    }

    public function canBeReviewedBy(User $user): bool
    {
        return $user->isAdmin() || $user->hasPermission('manual_time.approve');
    }

    public function startLabel(): string
    {
        return substr((string) $this->start_time, 0, 5);
    }

    public function endLabel(): string
    {
        return substr((string) $this->end_time, 0, 5);
    }

    public static function durationSeconds(string $startTime, string $endTime): int
    {
        [$startHour, $startMinute] = array_map('intval', explode(':', $startTime));
        [$endHour, $endMinute] = array_map('intval', explode(':', $endTime));

        return max(0, (($endHour * 3600) + ($endMinute * 60)) - (($startHour * 3600) + ($startMinute * 60)));
    }
}
