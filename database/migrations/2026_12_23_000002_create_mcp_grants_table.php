<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per merchant connection to Claude. Only hashes are stored.
        Schema::create('mcp_grants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('client_id', 100);
            $table->string('redirect_uri', 255);
            $table->string('code_challenge', 128);
            $table->string('password_fingerprint', 64);

            $table->string('code_hash', 64)->unique();
            $table->dateTime('code_expires_at');
            $table->dateTime('code_used_at')->nullable();

            $table->string('access_hash', 64)->nullable()->unique();
            $table->dateTime('access_expires_at')->nullable();
            $table->string('refresh_hash', 64)->nullable()->unique();
            $table->dateTime('refresh_expires_at')->nullable();
            $table->string('previous_refresh_hash', 64)->nullable()->index();
            $table->dateTime('refreshed_at')->nullable();

            $table->dateTime('last_used_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_grants');
    }
};
