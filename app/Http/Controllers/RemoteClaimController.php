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

    /**
     * Phone leaves the paired session (explicit disconnect or browser close).
     * TV is notified via WS `remote_left` then the room is ended/kicked.
     */
    public function leave(Request $request, string $sessionId): JsonResponse
    {
        $token = $this->extractRemoteToken($request);
        if (! $token) {
            return response()->json([
                'success' => false,
                'message' => 'Remote token required',
            ], 401);
        }

        $session = $this->sessions->findByRemoteToken($token);
        if (! $session || $session->id !== $sessionId) {
            // Idempotent — already ended / different session.
            return response()->json([
                'success' => true,
                'message' => 'Session already cleared',
            ]);
        }

        $reason = trim((string) $request->input('reason', 'phone_leave')) ?: 'phone_leave';
        $this->sessions->remoteLeave($session, $reason);

        return response()->json([
            'success' => true,
            'message' => 'Remote left',
        ]);
    }

    private function extractRemoteToken(Request $request): ?string
    {
        $header = $request->header('X-Cinema-Remote-Token');
        if (is_string($header) && $header !== '') {
            return $header;
        }

        $bearer = $request->bearerToken();
        if (is_string($bearer) && $bearer !== '') {
            return $bearer;
        }

        // navigator.sendBeacon cannot set Authorization — token in JSON body.
        $bodyToken = $request->input('remoteToken');

        return is_string($bodyToken) && $bodyToken !== '' ? $bodyToken : null;
    }
}
