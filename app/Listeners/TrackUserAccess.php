<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\UserPresence;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Http\Request;

class TrackUserAccess
{
    public function handleLogin(Login $event): void
    {
        $user = $event->user;
        if ($event->guard !== 'web' || !$user instanceof User || !$user->activo) {
            return;
        }

        $accessedAt = now();
        $updated = User::query()
            ->whereKey($user->id)
            ->where('activo', true)
            ->where(fn ($query) => $query->whereNull('ultimo_acceso')->orWhere('ultimo_acceso', '<', $accessedAt))
            ->toBase()
            ->update(['ultimo_acceso' => $accessedAt]);

        if ($updated) {
            $user->ultimo_acceso = $accessedAt;
            $user->syncOriginalAttribute('ultimo_acceso');
        }
    }

    public function handleLogout(Logout $event): void
    {
        $request = app(Request::class);
        if ($event->guard === 'web' && $event->user instanceof User && $request->hasSession()) {
            app(UserPresence::class)->signOut($event->user, $request->session()->getId());
        }
    }
}
