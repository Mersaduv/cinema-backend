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

        $state = $validator->validated();
        $session->forceFill([
            'tv_state' => $state,
            'last_tv_heartbeat_at' => now(),
        ])->save();

        // Mirror movie.af screen_state onto the WS relay for phone URL sync.
        $this->publishScreenState($session->id, $state);

        return response()->json([
            'success' => true,
            'data' => ['sessionId' => $session->id],
        ]);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function publishScreenState(string $sessionId, array $state): void
    {
        $publishUrl = (string) config('cinema.remote_ws_publish_url', '');
        if ($publishUrl === '') {
            return;
        }

        $message = array_merge([
            'type' => 'screen_state',
            'language' => 'fa',
        ], $state);

        if (! isset($message['screen']) && isset($state['screen'])) {
            $message['screen'] = $state['screen'];
        }

        $secret = (string) config('cinema.remote_ws_publish_secret', '');
        $payload = json_encode([
            'sessionId' => $sessionId,
            'fromRole' => 'tv',
            'message' => $message,
        ], JSON_UNESCAPED_UNICODE);

        if ($payload === false) {
            return;
        }

        try {
            $headers = "Content-Type: application/json\r\nContent-Length: ".strlen($payload)."\r\n";
            if ($secret !== '') {
                $headers .= 'X-Cinema-Remote-Publish: '.$secret."\r\n";
            }
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => $headers,
                    'content' => $payload,
                    'timeout' => 0.35,
                    'ignore_errors' => true,
                ],
            ]);
            @file_get_contents($publishUrl, false, $ctx);
        } catch (\Throwable) {
            // ignore
        }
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
