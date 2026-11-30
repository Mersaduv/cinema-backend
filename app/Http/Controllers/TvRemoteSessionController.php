<?php

namespace App\Http\Controllers;

use App\Models\TvRemoteSession;
use App\Services\Cinema\RemoteSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class TvRemoteSessionController extends Controller
{
    public function __construct(
        private readonly RemoteSessionService $sessions,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $deviceLabel = $request->string('device_label')->toString() ?: null;
        $created = $this->sessions->createSession($deviceLabel);

        return response()->json([
            'success' => true,
            'data' => $this->publicPairingPayload(
                $created['session'],
                $created['pairingCode'],
                $created['pairingTicket'],
                $created['tvToken'],
            ),
        ], 201);
    }

    public function refresh(Request $request, string $sessionId): JsonResponse
    {
        $session = $this->authorizeTvSession($request, $sessionId);
        if ($session instanceof JsonResponse) {
            return $session;
        }

        $refreshed = $this->sessions->refreshPairing($session);

        return response()->json([
            'success' => true,
            'data' => $this->publicPairingPayload(
                $refreshed['session'],
                $refreshed['pairingCode'],
                $refreshed['pairingTicket'],
                $this->extractPresentedTvToken($request) ?? '',
            ),
        ]);
    }

    public function heartbeat(Request $request, string $sessionId): JsonResponse
    {
        $session = $this->authorizeTvSession($request, $sessionId);
        if ($session instanceof JsonResponse) {
            return $session;
        }

        $session->forceFill(['last_tv_heartbeat_at' => now()])->save();

        return response()->json([
            'success' => true,
            'data' => [
                'sessionId' => $session->id,
                'status' => $session->status,
            ],
        ]);
    }

    public function publishState(Request $request, string $sessionId): JsonResponse
    {
        $session = $this->authorizeTvSession($request, $sessionId);
        if ($session instanceof JsonResponse) {
            return $session;
        }

        $validator = Validator::make($request->all(), [
            'screen' => 'nullable|string|max:64',
            'title' => 'nullable|string|max:255',
            'playing' => 'nullable|boolean',
            'canPlay' => 'nullable|boolean',
            'currentTime' => 'nullable|numeric|min:0',
            'duration' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $session->forceFill([
            'tv_state' => $validator->validated(),
            'last_tv_heartbeat_at' => now(),
        ])->save();

        return response()->json([
            'success' => true,
            'data' => ['sessionId' => $session->id],
        ]);
    }

    public function destroy(Request $request, string $sessionId): JsonResponse
    {
        $session = $this->authorizeTvSession($request, $sessionId);
        if ($session instanceof JsonResponse) {
            return $session;
        }

        $this->sessions->endSession($session);

        return response()->json([
            'success' => true,
            'message' => 'Session ended',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function publicPairingPayload(
        TvRemoteSession $session,
        string $pairingCode,
        string $pairingTicket,
        string $tvToken,
    ): array {
        $frontend = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:3000')), '/');
        $remoteUrl = $frontend.'/remote#ticket='.$pairingTicket;
        $manualUrl = $frontend.'/remote?code='.$pairingCode;

        return [
            'sessionId' => $session->id,
            'pairingCode' => $pairingCode,
            'tvToken' => $tvToken,
            'pairingExpiresAt' => optional($session->pairing_expires_at)?->toIso8601String(),
            'qrUrl' => $remoteUrl,
            'remoteUrl' => $manualUrl,
            'status' => $session->status,
        ];
    }

    private function authorizeTvSession(Request $request, string $sessionId): TvRemoteSession|JsonResponse
    {
        $token = $this->extractPresentedTvToken($request);
        if (! $token) {
            return response()->json([
                'success' => false,
                'message' => 'TV token required',
            ], 401);
        }

        $session = $this->sessions->findByTvToken($token);
        if (! $session || $session->id !== $sessionId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized TV session',
            ], 403);
        }

        return $session;
    }

    private function extractPresentedTvToken(Request $request): ?string
    {
        $header = $request->header('X-Cinema-TV-Token');
        if (is_string($header) && $header !== '') {
            return $header;
        }

        $bearer = $request->bearerToken();

        return is_string($bearer) && $bearer !== '' ? $bearer : null;
    }
}
