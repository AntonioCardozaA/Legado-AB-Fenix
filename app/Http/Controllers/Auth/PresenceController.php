<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\UserPresence;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PresenceController extends Controller
{
    public function __invoke(Request $request, UserPresence $presence): Response
    {
        $presence->touch($request->user(), $request->session()->getId());

        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }
}
