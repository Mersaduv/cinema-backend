<?php

namespace App\Http\Controllers;

use App\Services\Cinema\RemoteSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * movie.af-style join: exchange role token for a short-lived WS ticket + URL.
 */
class RemoteJoinController extends Controller
{
    public const TICKET_TTL_SECONDS = 120;

    public function __construct(
        private readonly RemoteSessionService $sessions,
    ) {}

    public function join(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'role' => 'required|string|in:phone,tv',
            'sessionId' => 'nullable|uuid',
            'token' => 'nullable|string|max:128',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $role = (string) $request->input('role');
        $token = (string) (
            $request->input('token')
            ?: $request->header('X-Cinema-Remote-Token')
            ?: $request->header('X-Cinema-TV-Token')
            ?: $request->bearerToken()
            ?: ''
        );

        if ($token === '') {
            return response()->json(['success' => false, 'message' => 'Token required'], 401);
        }

        $session = $role === 'tv'
            ? $this->sessions->findByTvToken($token)
            : $this->sessions->findByRemoteToken($token);

        if (! $session) {
            return response()->json(['success' => false, 'message' => 'Invalid token'], 403);
        }

        $sessionId = (string) $request->input('sessionId', '');
        if ($sessionId !== '' && $sessionId !== $session->id) {
            return response()->json(['success' => false, 'message' => 'Session mismatch'], 403);
        }

        $ticket = Str::random(40);
        Cache::put(
            $this->ticketKey($ticket),
            [
                'sessionId' => $session->id,
                'role' => $role,
                'createdAt' => now()->getTimestamp(),
            ],
            now()->addSeconds(self::TICKET_TTL_SECONDS),
        );

        $wsBase = rtrim((string) config('cinema.remote_ws_public_url', env('REMOTE_WS_PUBLIC_URL', 'ws://127.0.0.1:8091')), '/');
        // Phones cannot open ws://127.0.0.1 on the server — rewrite to the API request host.
        if (preg_match('/^wss?:\/\/(127\.0\.0\.1|localhost)(:\d+)?/i', $wsBase)) {
            $reqHost = $request->getHost();
            if (is_string($reqHost) && $reqHost !== '' && ! in_array($reqHost, ['127.0.0.1', 'localhost'], true)) {
                $port = parse_url($wsBase, PHP_URL_PORT) ?: 8091;
                $scheme = str_starts_with(strtolower($wsBase), 'wss') ? 'wss' : 'ws';
                $wsBase = $scheme.'://'.$reqHost.':'.$port;
            }
        }
        $wsUrl = $wsBase.'/ws?ticket='.urlencode($ticket)
            .'&role='.urlencode($role)
            .'&sessionId='.urlencode($session->id);

        $payload = [
            'sessionId' => $session->id,
            'role' => $role,
            'ticket' => $ticket,
            'expiresIn' => self::TICKET_TTL_SECONDS,
        ];

        if ($role === 'phone') {
            $payload['phoneWsUrl'] = $wsUrl;
        } else {
            $payload['tvWsUrl'] = $wsUrl;
        }

        return response()->json([
            'success' => true,
            'data' => $payload,
        ]);
    }

    /**
     * Called by cinema-remote-server on each WS handshake.
     */
    public function wsAuth(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ticket' => 'required|string|max:128',
            'role' => 'nullable|string|in:phone,tv',
            'sessionId' => 'nullable|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
            ], 422);
        }

        $ticket = (string) $request->input('ticket');
        $record = Cache::get($this->ticketKey($ticket));
        if (! is_array($record) || empty($record['sessionId']) || empty($record['role'])) {
            return response()->json(['success' => false, 'message' => 'Invalid or expired ticket'], 403);
        }

        $roleHint = (string) $request->input('role', '');
        if ($roleHint !== '' && $roleHint !== $record['role']) {
            return response()->json(['success' => false, 'message' => 'Role mismatch'], 403);
        }

        $sessionHint = (string) $request->input('sessionId', '');
        if ($sessionHint !== '' && $sessionHint !== $record['sessionId']) {
            return response()->json(['success' => false, 'message' => 'Session mismatch'], 403);
        }

        // Keep ticket until TTL — React remounts / brief WS retries may re-auth
        // the same ticket. Burning on first touch caused join→ws→close storms.
        return response()->json([
            'success' => true,
            'data' => [
                'sessionId' => $record['sessionId'],
                'role' => $record['role'],
            ],
        ]);
    }

    private function ticketKey(string $ticket): string
    {
        return 'tv_remote_ws_ticket:'.$ticket;
    }
}
