<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\UserPresence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): Response
    {
        return response()
            ->view('auth.login')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }

    /**
     * Return the active CSRF token for stale login pages.
     */
    public function csrfToken(): JsonResponse
    {
        return response()
            ->json([
                'token' => csrf_token(),
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request, UserPresence $presence): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        $request->session()->put('auth_session_version', (int) $request->user()->session_version);
        $presence->touch($request->user(), $request->session()->getId());

        $request->session()->forget('url.intended');

        if ($request->user()?->usesPasteurizadoraExcentricosAccessProfile()) {
            return redirect()->to(route('pasteurizadora.analisis-pasteurizadora.excentricos.index', absolute: false));
        }

        return redirect()->to(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
