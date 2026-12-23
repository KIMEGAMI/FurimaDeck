<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\EmailVerificationSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EmailVerificationPromptController extends Controller
{
    /**
     * Display the email verification prompt.
     */
    public function __invoke(Request $request, EmailVerificationSession $verificationSession): RedirectResponse|View
    {
        return $request->user()?->hasVerifiedEmail()
                    ? redirect()->intended(route((bool) config('furimadeck.cutover_enabled') ? 'furimadeck-dashboard' : 'dashboard', absolute: false))
                    : view('auth.verify-email', ['pendingUser' => $verificationSession->pendingUser($request)]);
    }
}
