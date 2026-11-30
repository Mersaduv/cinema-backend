<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TvRemoteSession extends Model
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'pairing_code_hash',
        'pairing_ticket_hash',
        'tv_token_hash',
        'remote_token_hash',
        'status',
        'device_label',
        'failed_attempts',
        'pairing_expires_at',
        'remote_expires_at',
        'paired_at',
        'last_tv_heartbeat_at',
        'last_remote_seen_at',
        'tv_state',
    ];

    protected function casts(): array
    {
        return [
            'pairing_expires_at' => 'datetime',
            'remote_expires_at' => 'datetime',
            'paired_at' => 'datetime',
            'last_tv_heartbeat_at' => 'datetime',
            'last_remote_seen_at' => 'datetime',
            'tv_state' => 'array',
            'failed_attempts' => 'integer',
        ];
    }

    public function isPairingExpired(): bool
    {
        return $this->pairing_expires_at !== null && $this->pairing_expires_at->isPast();
    }

    public function isRemoteExpired(): bool
    {
        return $this->remote_expires_at !== null && $this->remote_expires_at->isPast();
    }
}
