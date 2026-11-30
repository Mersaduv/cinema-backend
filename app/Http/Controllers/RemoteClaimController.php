<?php

namespace App\Http\Controllers;

use App\Services\Cinema\RemoteSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class RemoteClaimController extends Controller
{
    public function __construct(
        private readonly RemoteSessionService $sessions,
    ) {}

    public function claim(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'code' => 'nullable|string|max:12',
            'ticket' => 'nullable|string|max:128',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $code = trim((string) $request->input('code', ''));
        $ticket = trim((string) $request->input('ticket', ''));

        if ($code === '' && $ticket === '') {
            return response()->json([
                'success' => false,
                'message' => 'کد یا تیکت الزامی است.',
            ], 422);
        }

        $rateKey = 'remote-claim:'.$request->ip();
        if (RateLimiter::tooManyAttempts($rateKey, 20)) {
            return response()->json([
                'success' => false,
                'message' => 'تلاش بیش از حد. کمی بعد دوباره امتحان کنید.',
            ], 429);
        }
        RateLimiter::hit($rateKey, 60);

        try {
            $claimed = $ticket !== ''
                ? $this->sessions->claimByTicket($ticket)
                : $this->sessions->claimByCode($code);
        } catch (RuntimeException $exception) {
            return response()->json([
                'success' => false,
                'message' => 'اتصال ممکن نیست.',
            ], 409);
        }

        if (! $claimed) {
            return response()->json([
                'success' => false,
                'message' => 'کد نامعتبر یا منقضی است.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'sessionId' => $claimed['session']->id,
                'remoteToken' => $claimed['remoteToken'],
                'expiresAt' => optional($claimed['session']->remote_expires_at)?->toIso8601String(),
            ],
        ]);
    }
}
