<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_presences', function (Blueprint $table): void {
            $table->char('session_hash', 64)->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('session_version');
            $table->unsignedBigInteger('expires_at')->index();
            $table->boolean('signed_out')->default(false);
            $table->index(['user_id', 'session_version', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_presences');
    }
};
