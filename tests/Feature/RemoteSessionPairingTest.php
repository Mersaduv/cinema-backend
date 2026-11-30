<?php

namespace Tests\Feature;

use App\Models\TvRemoteSession;
use App\Services\Cinema\RemoteSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RemoteSessionPairingTest extends TestCase
{
    use RefreshDatabase;

    public function test_tv_can_create_session_with_six_digit_code(): void
    {
        $response = $this->postJson('/api/tv/sessions', [
            'device_label' => 'test-tv',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true);

        $code = $response->json('data.pairingCode');
        $this->assertIsString($code);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertNotEmpty($response->json('data.tvToken'));
        $this->assertNotEmpty($response->json('data.sessionId'));
        $this->assertStringContainsString('/remote#ticket=', (string) $response->json('data.qrUrl'));
    }

    public function test_remote_can_claim_with_code_once(): void
    {
        $create = $this->postJson('/api/tv/sessions')->assertCreated();
        $code = $create->json('data.pairingCode');
        $sessionId = $create->json('data.sessionId');

        $claim = $this->postJson('/api/remote/claim', ['code' => $code]);
        $claim->assertOk()
            ->assertJsonPath('data.sessionId', $sessionId);
        $this->assertNotEmpty($claim->json('data.remoteToken'));

        $this->postJson('/api/remote/claim', ['code' => $code])
            ->assertNotFound();
    }

    public function test_qr_ticket_claim_and_replay_rejected(): void
    {
        $create = $this->postJson('/api/tv/sessions')->assertCreated();
        $qrUrl = (string) $create->json('data.qrUrl');
        $ticket = (string) parse_url($qrUrl, PHP_URL_FRAGMENT);
        $this->assertTrue(str_starts_with($ticket, 'ticket='));
        $ticketValue = substr($ticket, strlen('ticket='));

        $this->postJson('/api/remote/claim', ['ticket' => $ticketValue])
            ->assertOk();

        $this->postJson('/api/remote/claim', ['ticket' => $ticketValue])
            ->assertNotFound();
    }

    public function test_second_remote_rejected_while_paired(): void
    {
        $create = $this->postJson('/api/tv/sessions')->assertCreated();
        $code = $create->json('data.pairingCode');

        $this->postJson('/api/remote/claim', ['code' => $code])->assertOk();

        // Pairing secrets are consumed on first claim; a second remote cannot join.
        $this->postJson('/api/remote/claim', ['code' => $code])->assertNotFound();
    }

    public function test_refresh_invalidates_previous_code(): void
    {
        $create = $this->postJson('/api/tv/sessions')->assertCreated();
        $sessionId = $create->json('data.sessionId');
        $tvToken = $create->json('data.tvToken');
        $oldCode = $create->json('data.pairingCode');

        $refresh = $this->postJson("/api/tv/sessions/{$sessionId}/refresh", [], [
            'Authorization' => 'Bearer '.$tvToken,
        ])->assertOk();

        $newCode = $refresh->json('data.pairingCode');
        $this->assertNotSame($oldCode, $newCode);

        $this->postJson('/api/remote/claim', ['code' => $oldCode])->assertNotFound();
        $this->postJson('/api/remote/claim', ['code' => $newCode])->assertOk();
    }

    public function test_unauthorized_tv_token_rejected(): void
    {
        $create = $this->postJson('/api/tv/sessions')->assertCreated();
        $sessionId = $create->json('data.sessionId');

        $this->postJson("/api/tv/sessions/{$sessionId}/refresh", [], [
            'Authorization' => 'Bearer wrong-token',
        ])->assertForbidden();
    }

    public function test_expired_pairing_code_rejected(): void
    {
        $service = app(RemoteSessionService::class);
        $created = $service->createSession('tv');
        TvRemoteSession::query()->whereKey($created['session']->id)->update([
            'pairing_expires_at' => now()->subMinute(),
        ]);

        $this->postJson('/api/remote/claim', ['code' => $created['pairingCode']])
            ->assertNotFound();
    }
}
