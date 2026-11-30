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
        if (RateLimiter::tooManyAttempts($rateKey, 40)) {
            $seconds = RateLimiter::availableIn($rateKey);

            return response()->json([
                'success' => false,
                'message' => "تلاش بیش از حد. لطفاً {$seconds} ثانیه دیگر دوباره امتحان کنید.",
                'retryAfter' => $seconds,
            ], 429)->header('Retry-After', (string) $seconds);
        }

        try {
            $claimed = $ticket !== ''
                ? $this->sessions->claimByTicket($ticket)
                : $this->sessions->claimByCode($code);
        } catch (RuntimeException $exception) {
            RateLimiter::hit($rateKey, 60);

            return response()->json([
                'success' => false,
                'message' => 'اتصال ممکن نیست.',
            ], 409);
        }

        if (! $claimed) {
            RateLimiter::hit($rateKey, 60);

            return response()->json([
                'success' => false,
                'message' => 'کد نامعتبر یا منقضی است.',
            ], 404);
        }

        RateLimiter::clear($rateKey);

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
