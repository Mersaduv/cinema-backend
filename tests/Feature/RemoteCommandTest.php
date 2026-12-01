<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RemoteCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_remote_can_queue_allowlisted_command_and_tv_can_pull(): void
    {
        $create = $this->postJson('/api/tv/sessions')->assertCreated();
        $sessionId = $create->json('data.sessionId');
        $tvToken = $create->json('data.tvToken');
        $code = $create->json('data.pairingCode');

        $claim = $this->postJson('/api/remote/claim', ['code' => $code])->assertOk();
        $remoteToken = $claim->json('data.remoteToken');

        $this->postJson("/api/remote/sessions/{$sessionId}/commands", [
            'version' => 1,
            'eventId' => 'evt-1',
            'type' => 'remote.key',
            'timestamp' => 1796030000000,
            'payload' => ['key' => 'RIGHT', 'action' => 'down'],
        ], [
            'Authorization' => 'Bearer '.$remoteToken,
        ])->assertOk()->assertJsonPath('data.queued', true);

        $pull = $this->getJson("/api/tv/sessions/{$sessionId}/commands", [
            'Authorization' => 'Bearer '.$tvToken,
        ])->assertOk();

        $this->assertSame('remote.key', $pull->json('data.events.0.type'));
        $this->assertSame('RIGHT', $pull->json('data.events.0.payload.key'));
    }

    public function test_rejects_unknown_command_type_and_destination(): void
    {
        $create = $this->postJson('/api/tv/sessions')->assertCreated();
        $sessionId = $create->json('data.sessionId');
        $code = $create->json('data.pairingCode');
        $remoteToken = $this->postJson('/api/remote/claim', ['code' => $code])
            ->json('data.remoteToken');

        $this->postJson("/api/remote/sessions/{$sessionId}/commands", [
            'version' => 1,
            'eventId' => 'evt-2',
            'type' => 'remote.navigate',
            'timestamp' => 1796030000000,
            'payload' => ['destination' => 'javascript:alert(1)'],
        ], [
            'Authorization' => 'Bearer '.$remoteToken,
        ])->assertStatus(422);
    }

    public function test_phone_and_tv_can_join_for_websocket_ticket(): void
    {
        $create = $this->postJson('/api/tv/sessions')->assertCreated();
        $sessionId = $create->json('data.sessionId');
        $tvToken = $create->json('data.tvToken');
        $code = $create->json('data.pairingCode');
        $remoteToken = $this->postJson('/api/remote/claim', ['code' => $code])
            ->json('data.remoteToken');

        $phoneJoin = $this->postJson('/api/remote/join', [
            'role' => 'phone',
            'sessionId' => $sessionId,
            'token' => $remoteToken,
        ])->assertOk();

        $this->assertNotEmpty($phoneJoin->json('data.phoneWsUrl'));
        $this->assertStringContainsString('ticket=', $phoneJoin->json('data.phoneWsUrl'));

        $tvJoin = $this->postJson('/api/remote/join', [
            'role' => 'tv',
            'sessionId' => $sessionId,
            'token' => $tvToken,
        ])->assertOk();

        $this->assertNotEmpty($tvJoin->json('data.tvWsUrl'));

        $ticket = $phoneJoin->json('data.ticket');
        $this->postJson('/api/remote/ws-auth', [
            'ticket' => $ticket,
            'role' => 'phone',
            'sessionId' => $sessionId,
        ])->assertOk()->assertJsonPath('data.role', 'phone');

        // Ticket is one-time.
        $this->postJson('/api/remote/ws-auth', [
            'ticket' => $ticket,
            'role' => 'phone',
        ])->assertStatus(403);
    }

    public function test_media_command_and_ack_flow(): void
    {
        $create = $this->postJson('/api/tv/sessions')->assertCreated();
        $sessionId = $create->json('data.sessionId');
        $tvToken = $create->json('data.tvToken');
        $code = $create->json('data.pairingCode');
        $remoteToken = $this->postJson('/api/remote/claim', ['code' => $code])
            ->json('data.remoteToken');

        $this->postJson("/api/remote/sessions/{$sessionId}/commands", [
            'version' => 1,
            'eventId' => 'evt-media-1',
            'type' => 'remote.media',
            'timestamp' => 1796030000000,
            'payload' => ['action' => 'seek_forward', 'seconds' => 10],
        ], [
            'Authorization' => 'Bearer '.$remoteToken,
        ])->assertOk();

        $this->postJson("/api/tv/sessions/{$sessionId}/acks", [
            'results' => [
                ['eventId' => 'evt-media-1', 'success' => true],
            ],
        ], [
            'Authorization' => 'Bearer '.$tvToken,
        ])->assertOk()->assertJsonPath('data.accepted', 1);
    }
}
