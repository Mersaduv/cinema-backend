<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tv_remote_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('pairing_code_hash', 128)->nullable()->index();
            $table->string('pairing_ticket_hash', 128)->nullable()->unique();
            $table->string('tv_token_hash', 128)->index();
            $table->string('remote_token_hash', 128)->nullable()->index();
            $table->string('status', 32)->default('pairing')->index();
            $table->string('device_label')->nullable();
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->timestamp('pairing_expires_at')->nullable()->index();
            $table->timestamp('remote_expires_at')->nullable();
            $table->timestamp('paired_at')->nullable();
            $table->timestamp('last_tv_heartbeat_at')->nullable();
            $table->timestamp('last_remote_seen_at')->nullable();
            $table->json('tv_state')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tv_remote_sessions');
    }
};
