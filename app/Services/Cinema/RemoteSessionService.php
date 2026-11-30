<?php

namespace App\Services\Cinema;

use App\Models\TvRemoteSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class RemoteSessionService
{
    public const PAIRING_TTL_SECONDS = 300;

    public const REMOTE_TTL_SECONDS = 1800;

    public const MAX_FAILED_ATTEMPTS = 5;

    /**
     * @return array{session: TvRemoteSession, pairingCode: string, pairingTicket: string, tvToken: string}
     */
    public function createSession(?string $deviceLabel = null): array
    {
        $pairingCode = $this->generateUniquePairingCode();
        $pairingTicket = $this->randomSecret(32);
        $tvToken = $this->randomSecret(40);

        $session = TvRemoteSession::query()->create([
            'pairing_code_hash' => $this->hashSecret($pairingCode),
            'pairing_ticket_hash' => $this->hashSecret($pairingTicket),
            'tv_token_hash' => $this->hashSecret($tvToken),
            'status' => 'pairing',
            'device_label' => $deviceLabel,
            'failed_attempts' => 0,
            'pairing_expires_at' => now()->addSeconds(self::PAIRING_TTL_SECONDS),
            'last_tv_heartbeat_at' => now(),
        ]);

        return [
            'session' => $session,
            'pairingCode' => $pairingCode,
            'pairingTicket' => $pairingTicket,
            'tvToken' => $tvToken,
        ];
    }

    /**
     * @return array{session: TvRemoteSession, pairingCode: string, pairingTicket: string}
     */
    public function refreshPairing(TvRemoteSession $session): array
    {
        if (! hash_equals('pairing', $session->status) && $session->status !== 'paired') {
            throw new RuntimeException('Session cannot refresh pairing.');
        }

        $pairingCode = $this->generateUniquePairingCode();
        $pairingTicket = $this->randomSecret(32);

        $session->forceFill([
            'pairing_code_hash' => $this->hashSecret($pairingCode),
            'pairing_ticket_hash' => $this->hashSecret($pairingTicket),
            'remote_token_hash' => null,
            'status' => 'pairing',
            'failed_attempts' => 0,
            'pairing_expires_at' => now()->addSeconds(self::PAIRING_TTL_SECONDS),
            'remote_expires_at' => null,
            'paired_at' => null,
        ])->save();

        return [
            'session' => $session->fresh(),
            'pairingCode' => $pairingCode,
            'pairingTicket' => $pairingTicket,
        ];
    }

    /**
     * @return array{session: TvRemoteSession, remoteToken: string}|null
     */
    public function claimByCode(string $code): ?array
    {
        $normalized = $this->normalizeCode($code);

        return DB::transaction(function () use ($normalized) {
            $sessions = TvRemoteSession::query()
                ->where('status', 'pairing')
                ->where('pairing_expires_at', '>', now())
                ->lockForUpdate()
                ->get();

            $match = null;
            foreach ($sessions as $session) {
                if ($session->pairing_code_hash && hash_equals($session->pairing_code_hash, $this->hashSecret($normalized))) {
                    $match = $session;
                    break;
                }
            }

            if (! $match) {
                return null;
            }

            return $this->completeClaim($match);
        });
    }

    /**
     * @return array{session: TvRemoteSession, remoteToken: string}|null
     */
    public function claimByTicket(string $ticket): ?array
    {
        $ticket = trim($ticket);
        if ($ticket === '') {
            return null;
        }

        return DB::transaction(function () use ($ticket) {
            $session = TvRemoteSession::query()
                ->where('status', 'pairing')
                ->where('pairing_expires_at', '>', now())
                ->where('pairing_ticket_hash', $this->hashSecret($ticket))
                ->lockForUpdate()
                ->first();

            if (! $session) {
                return null;
            }

            return $this->completeClaim($session);
        });
    }

    public function findByTvToken(string $token): ?TvRemoteSession
    {
        $hash = $this->hashSecret(trim($token));

        return TvRemoteSession::query()
            ->where('tv_token_hash', $hash)
            ->whereIn('status', ['pairing', 'paired'])
            ->first();
    }

    public function findByRemoteToken(string $token): ?TvRemoteSession
    {
        $hash = $this->hashSecret(trim($token));

        $session = TvRemoteSession::query()
            ->where('remote_token_hash', $hash)
            ->where('status', 'paired')
            ->first();

        if (! $session || $session->isRemoteExpired()) {
            return null;
        }

        return $session;
    }

    public function registerFailedAttempt(TvRemoteSession $session): void
    {
        $session->failed_attempts = (int) $session->failed_attempts + 1;
        if ($session->failed_attempts >= self::MAX_FAILED_ATTEMPTS) {
            $session->status = 'locked';
            $session->pairing_code_hash = null;
            $session->pairing_ticket_hash = null;
        }
        $session->save();
    }

    public function endSession(TvRemoteSession $session): void
    {
        $session->forceFill([
            'status' => 'ended',
            'pairing_code_hash' => null,
            'pairing_ticket_hash' => null,
            'remote_token_hash' => null,
        ])->save();
    }

    /**
     * @return array{session: TvRemoteSession, remoteToken: string}
     */
    private function completeClaim(TvRemoteSession $session): array
    {
        if ($session->remote_token_hash) {
            throw new RuntimeException('Session already has a remote.');
        }

        if ((int) $session->failed_attempts >= self::MAX_FAILED_ATTEMPTS) {
            throw new RuntimeException('Session locked.');
        }

        $remoteToken = $this->randomSecret(40);

        $session->forceFill([
            'remote_token_hash' => $this->hashSecret($remoteToken),
            'status' => 'paired',
            'paired_at' => now(),
            'remote_expires_at' => now()->addSeconds(self::REMOTE_TTL_SECONDS),
            'pairing_code_hash' => null,
            'pairing_ticket_hash' => null,
            'last_remote_seen_at' => now(),
        ])->save();

        return [
            'session' => $session->fresh(),
            'remoteToken' => $remoteToken,
        ];
    }

    private function generateUniquePairingCode(): string
    {
        for ($i = 0; $i < 30; $i++) {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $hash = $this->hashSecret($code);
            $exists = TvRemoteSession::query()
                ->where('pairing_code_hash', $hash)
                ->where('status', 'pairing')
                ->where('pairing_expires_at', '>', now())
                ->exists();
            if (! $exists) {
                return $code;
            }
        }

        throw new RuntimeException('Unable to allocate pairing code.');
    }

    private function normalizeCode(string $code): string
    {
        $western = strtr(trim($code), [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        return preg_replace('/\D+/', '', $western) ?? '';
    }

    private function randomSecret(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    private function hashSecret(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }
}
