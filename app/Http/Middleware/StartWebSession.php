<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;

class StartWebSession extends StartSession
{
    protected function handleStatefulRequest(Request $request, $session, Closure $next)
    {
        if (!$request->routeIs('presence.touch', 'admin.users.presence')) {
            return parent::handleStatefulRequest($request, $session, $next);
        }

        // Polling can read an existing session, but cannot extend it or restore it from a remember-me cookie.
        $request->cookies->remove(Auth::guard('web')->getRecallerName());
        $request->setLaravelSession($this->startSession($request, $session));

        $response = $next($request);
        $response->headers->removeCookie('XSRF-TOKEN', config('session.path'), config('session.domain'));

        return $response;
    }
}
