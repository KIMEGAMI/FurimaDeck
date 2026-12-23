<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\EmailVerificationDelivery;
use App\Services\EmailVerificationSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EmailVerificationNotificationController extends Controller
{
    public function __construct(
        private readonly EmailVerificationDelivery $emailVerificationDelivery,
        private readonly EmailVerificationSession $verificationSession,
    ) {}

    /**
     * Send a new email verification notification.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $user ??= $this->verificationSession->pendingUser($request);
        if ($user === null) {
            return back()->with('status', 'verification-link-requested');
        }

        if ($user->hasVerifiedEmail()) {
            return redirect()->intended(route('dashboard', absolute: false));
        }

        $sent = $this->emailVerificationDelivery->send($user, 'verification_resend');

        if (! $sent) {
            return back()->with('status', EmailVerificationDelivery::failureStatus());
        }

        return back()->with('status', EmailVerificationDelivery::sentStatus());
    }
}
