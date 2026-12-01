<?php

namespace App\Http\Controllers;

use App\Services\Cinema\RemoteSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

class RemoteCommandController extends Controller
{
    private const ALLOWED_KEYS = ['UP', 'DOWN', 'LEFT', 'RIGHT', 'OK', 'BACK', 'HOME'];

    private const ALLOWED_DESTINATIONS = ['home', 'movies', 'series', 'channels', 'search', 'settings'];

    private const ALLOWED_MEDIA = [
        'play', 'pause', 'toggle', 'seek', 'seek_forward', 'seek_backward', 'volume_up', 'volume_down', 'mute',
    ];

    public function __construct(
        private readonly RemoteSessionService $sessions,
    ) {}

    public function store(Request $request, string $sessionId): JsonResponse
    {
        $session = $this->authorizeRemote($request, $sessionId);
        if ($session instanceof JsonResponse) {
            return $session;
        }

        $validator = Validator::make($request->all(), [
            'version' => 'required|integer|in:1',
            'eventId' => 'required|string|max:64',
            'type' => 'required|string|in:remote.key,remote.navigate,remote.text,remote.media',
            'timestamp' => 'required|integer',
            'payload' => 'required|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $type = (string) $request->input('type');
        $payload = (array) $request->input('payload');

        if (! $this->payloadAllowed($type, $payload)) {
            return response()->json([
                'success' => false,
                'message' => 'Command rejected by allowlist',
            ], 422);
        }

        $event = [
            'version' => 1,
            'eventId' => (string) $request->input('eventId'),
            'type' => $type,
            'timestamp' => (int) $request->input('timestamp'),
            'payload' => $payload,
            'queuedAt' => now()->getTimestampMs(),
        ];

        $key = $this->queueKey($session->id);
        $queue = Cache::get($key, []);
        if (! is_array($queue)) {
            $queue = [];
        }
        $queue[] = $event;
        // Keep a short buffer for TV poll consumers until Reverb is wired.
        $queue = array_slice($queue, -50);
        Cache::put($key, $queue, now()->addMinutes(10));

        // Fan-out to live WS peers (movie.af-style relay) when remote-server is up.
        $this->publishToRelay($session->id, $event);

        // Throttle DB heartbeat writes — key traffic is high during D-pad use.
        $seenKey = 'tv_remote_seen_throttle:'.$session->id;
        if (! Cache::has($seenKey)) {
            Cache::put($seenKey, 1, now()->addSeconds(3));
            $session->forceFill(['last_remote_seen_at' => now()])->save();
        }

        return response()->json([
            'success' => true,
            'data' => [
                'eventId' => $event['eventId'],
                'queued' => true,
            ],
        ]);
    }

    public function ack(Request $request, string $sessionId): JsonResponse
    {
        $session = $this->authorizeTv($request, $sessionId);
        if ($session instanceof JsonResponse) {
            return $session;
        }

        $validator = Validator::make($request->all(), [
            'results' => 'required|array|max:50',
            'results.*.eventId' => 'required|string|max:64',
            'results.*.success' => 'required|boolean',
            'results.*.code' => 'nullable|string|max:64',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $key = 'tv_remote_ack_queue:'.$session->id;
        $queue = Cache::get($key, []);
        if (! is_array($queue)) {
            $queue = [];
        }

        foreach ($validator->validated()['results'] as $result) {
            $queue[] = [
                'type' => ((bool) $result['success']) ? 'command.ack' : 'command.error',
                'eventId' => (string) $result['eventId'],
                'code' => $result['code'] ?? null,
                'timestamp' => now()->getTimestampMs(),
            ];
        }

        Cache::put($key, array_slice($queue, -50), now()->addMinutes(10));

        return response()->json([
            'success' => true,
            'data' => ['accepted' => count($validator->validated()['results'])],
        ]);
    }

    /**
     * Temporary TV poll endpoint until realtime transport is deployed.
     */
    public function pull(Request $request, string $sessionId): JsonResponse
    {
        $session = $this->authorizeTv($request, $sessionId);
        if ($session instanceof JsonResponse) {
            return $session;
        }

        $key = $this->queueKey($session->id);
        $queue = Cache::pull($key, []);
        if (! is_array($queue)) {
            $queue = [];
        }

        // Avoid writing MySQL on every ~120ms poll — throttle heartbeat.
        $hbKey = 'tv_remote_hb_throttle:'.$session->id;
        if (! Cache::has($hbKey)) {
            Cache::put($hbKey, 1, now()->addSeconds(5));
            $session->forceFill(['last_tv_heartbeat_at' => now()])->save();
        }

        return response()->json([
            'success' => true,
            'data' => [
                'events' => array_values($queue),
            ],
        ]);
    }

    private function authorizeRemote(Request $request, string $sessionId): \App\Models\TvRemoteSession|JsonResponse
    {
        $token = $request->header('X-Cinema-Remote-Token') ?: $request->bearerToken();
        if (! is_string($token) || $token === '') {
            return response()->json(['success' => false, 'message' => 'Remote token required'], 401);
        }

        $session = $this->sessions->findByRemoteToken($token);
        if (! $session || $session->id !== $sessionId) {
            return response()->json(['success' => false, 'message' => 'Unauthorized remote'], 403);
        }

        return $session;
    }

    private function authorizeTv(Request $request, string $sessionId): \App\Models\TvRemoteSession|JsonResponse
    {
        $token = $request->header('X-Cinema-TV-Token') ?: $request->bearerToken();
        if (! is_string($token) || $token === '') {
            return response()->json(['success' => false, 'message' => 'TV token required'], 401);
        }

        $session = $this->sessions->findByTvToken($token);
        if (! $session || $session->id !== $sessionId) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        return $session;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payloadAllowed(string $type, array $payload): bool
    {
        return match ($type) {
            'remote.key' => isset($payload['key'])
                && in_array(strtoupper((string) $payload['key']), self::ALLOWED_KEYS, true),
            'remote.navigate' => isset($payload['destination'])
                && in_array((string) $payload['destination'], self::ALLOWED_DESTINATIONS, true),
            'remote.text' => isset($payload['value'])
                && is_string($payload['value'])
                && mb_strlen($payload['value']) <= 100,
            'remote.media' => isset($payload['action'])
                && in_array((string) $payload['action'], self::ALLOWED_MEDIA, true),
            default => false,
        };
    }

    private function queueKey(string $sessionId): string
    {
        return 'tv_remote_cmd_queue:'.$sessionId;
    }

    /**
     * Best-effort publish into cinema-remote-server room.
     *
     * @param  array<string, mixed>  $event
     */
    private function publishToRelay(string $sessionId, array $event): void
    {
        $publishUrl = (string) config('cinema.remote_ws_publish_url', '');
        if ($publishUrl === '') {
            return;
        }

        $secret = (string) config('cinema.remote_ws_publish_secret', '');
        $payload = json_encode([
            'sessionId' => $sessionId,
            'fromRole' => 'phone',
            'message' => $event,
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
            // Relay downtime must not break HTTP command queue.
        }
    }
}
