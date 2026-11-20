<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DoorOpeningService;
use App\Support\WorkSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DoorOpeningController extends Controller
{
    public function __construct(private readonly DoorOpeningService $doorOpenings)
    {
    }

    public function claim(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->isStaff()) {
            return response()->json([
                'message' => 'Only staff members can claim the door-open bonus.',
            ], 403);
        }

        $result = $this->doorOpenings->claim($user);
        $opening = $result['opening'];

        if ($opening->user_id !== $user->id) {
            return response()->json([
                'message' => "Today's door-open bonus was already claimed by {$opening->user->name}.",
                'claimed' => false,
                'door_opening' => $this->doorOpenings->payload($opening, $user),
            ], 409);
        }

        return response()->json([
            'message' => $result['created']
                ? 'Door-open bonus claimed. It is waiting for admin approval.'
                : "You already claimed today's door-open bonus.",
            'claimed' => true,
            'already_claimed' => ! $result['created'],
            'door_opening' => $this->doorOpenings->payload($opening, $user),
        ], $result['created'] ? 201 : 200);
    }

    public function today(Request $request): JsonResponse
    {
        return response()->json([
            'date' => WorkSchedule::now()->toDateString(),
            'bonus_seconds' => $this->doorOpenings->bonusSeconds(),
            'door_opening' => $this->doorOpenings->todayPayload($request->user()),
        ]);
    }
}
