<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

/**
 * TV guest bootstrap — mirrors tv.movie.af /api/client/profile/create-guest.
 * Idempotent per deviceId; no login required.
 */
class ClientGuestProfileController extends Controller
{
    public function createGuest(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'deviceId' => ['required', 'string', 'min:8', 'max:96'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'deviceId required',
                'errors' => $validator->errors(),
            ], 422);
        }

        $deviceId = trim((string) $validator->validated()['deviceId']);
        $cacheKey = 'tv_guest_profile:'.$deviceId;

        $profile = Cache::remember($cacheKey, now()->addDays(30), function () use ($deviceId) {
            return [
                'id' => 'guest_'.substr(hash('sha256', $deviceId), 0, 16),
                'type' => 'guest',
                'displayName' => 'حساب مهمان',
                'deviceId' => $deviceId,
                'createdAt' => now()->toIso8601String(),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => [
                'profile' => $profile,
            ],
        ]);
    }
}
