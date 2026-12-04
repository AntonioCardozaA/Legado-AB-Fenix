<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class UserPresence
{
    public const ONLINE_SECONDS = 90;

    public function touch(User $user, string $sessionId): void
    {
        $sessionHash = hash('sha256', $sessionId);
        $expiresAt = now()->timestamp + self::ONLINE_SECONDS;

        $inserted = DB::table('user_presences')->insertOrIgnore([
            'session_hash' => $sessionHash,
            'user_id' => $user->id,
            'session_version' => $user->session_version,
            'expires_at' => $expiresAt,
        ]);

        if (!$inserted) {
            DB::table('user_presences')
                ->where('session_hash', $sessionHash)
                ->where('user_id', $user->id)
                ->where('session_version', $user->session_version)
                ->where('signed_out', false)
                ->where('expires_at', '<', $expiresAt)
                ->update(['expires_at' => $expiresAt]);
        }
    }

    public function signOut(User $user, string $sessionId): void
    {
        // Preserve the sign-out so a heartbeat already in flight cannot revive this session.
        DB::table('user_presences')->upsert([
            'session_hash' => hash('sha256', $sessionId),
            'user_id' => $user->id,
            'session_version' => $user->session_version,
            'expires_at' => now()->timestamp,
            'signed_out' => true,
        ], ['session_hash'], ['expires_at', 'signed_out']);
    }

    public function prune(): void
    {
        DB::table('user_presences')->where('expires_at', '<', now()->subDay()->timestamp)->delete();
    }
}
