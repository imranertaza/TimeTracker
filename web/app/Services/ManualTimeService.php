<?php

namespace App\Services;

use App\Models\ManualTime;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ManualTimeService
{
    /**
     * @return array<string, mixed>
     */
    public function validated(Request $request, bool $withUser = false): array
    {
        $rules = [
            'work_date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'note' => ['nullable', 'string', 'max:500'],
        ];

        if ($withUser) {
            $rules['user_id'] = [
                'required',
                Rule::exists('users', 'id')->whereIn('role', \App\Models\Role::trackedSlugs()),
            ];
        }

        return $request->validate($rules);
    }

    /**
     * Create or update a manual time row. Approved rows must be unapproved
     * before they can be changed.
     *
     * @param array<string, mixed> $data
     */
    public function save(
        User $target,
        array $data,
        User $actor,
        ?ManualTime $manualTime = null,
        bool $approve = false,
    ): ManualTime {
        $duration = ManualTime::durationSeconds($data['start_time'], $data['end_time']);

        if ($duration <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'end_time' => 'The end time must be after the start time.',
            ]);
        }

        $canApprove = $approve && ($actor->isAdmin() || $actor->hasPermission('manual_time.approve'));

        $attributes = [
            'user_id' => $target->id,
            'work_date' => $data['work_date'],
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'duration_seconds' => $duration,
            'note' => $data['note'] ?? null,
            'status' => $canApprove ? ManualTime::STATUS_APPROVED : ManualTime::STATUS_PENDING,
        ];

        if ($manualTime) {
            abort_if($manualTime->isApproved(), 403, 'Unapprove this manual time before editing it.');
            $manualTime->fill($attributes);
            $manualTime->reviewed_by = $canApprove ? $actor->id : null;
            $manualTime->reviewed_at = $canApprove ? now() : null;
            $manualTime->save();

            return $manualTime;
        }

        $attributes['created_by'] = $actor->id;
        $attributes['reviewed_by'] = $canApprove ? $actor->id : null;
        $attributes['reviewed_at'] = $canApprove ? now() : null;

        return ManualTime::query()->create($attributes);
    }

    public function approve(ManualTime $manualTime, User $actor): void
    {
        $manualTime->forceFill([
            'status' => ManualTime::STATUS_APPROVED,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
        ])->save();
    }

    public function unapprove(ManualTime $manualTime, User $actor): void
    {
        $manualTime->forceFill([
            'status' => ManualTime::STATUS_PENDING,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
        ])->save();
    }

    public function reject(ManualTime $manualTime, User $actor): void
    {
        $manualTime->forceFill([
            'status' => ManualTime::STATUS_REJECTED,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
        ])->save();
    }
}
