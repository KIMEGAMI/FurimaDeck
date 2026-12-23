<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\EmailVerificationDelivery;
use App\Services\EmailVerificationSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    public function __construct(
        private readonly EmailVerificationDelivery $emailVerificationDelivery,
        private readonly EmailVerificationSession $verificationSession,
    ) {}

    public function create(): View
    {
        $this->ensureBetaRegistrationMailConfigured();

        return view('auth.register');
    }

    /**
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $this->ensureBetaRegistrationMailConfigured();
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'terms_accepted' => ['accepted'],
            'privacy_accepted' => ['accepted'],
        ]);

        $email = Str::lower((string) $request->email);
        $existingUser = User::where('email', $email)->first();

        if ($existingUser instanceof User) {
            return $this->handleExistingRegistrationAttempt($request, $existingUser);
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $email,
            'password' => Hash::make($request->password),
        ]);

        $this->verificationSession->remember($request, $user);

        if (! $this->emailVerificationDelivery->send($user, 'registration')) {
            return $this->redirectToVerificationNoticeWithMailWarning();
        }

        return redirect()->route('verification.notice');
    }

    private function ensureBetaRegistrationMailConfigured(): void
    {
        if (! config('furimadeck_beta.free_beta_enabled')) {
            return;
        }

        $mailer = config('mail.default');
        $transport = is_string($mailer) ? config("mail.mailers.{$mailer}.transport") : null;

        // The isolated synthetic acceptance fixture must use memory mail only.
        if (app()->environment('testing') && $mailer === 'array' && $transport === 'array'
            && config('queue.default') === 'furima_probe_disabled') {
            return;
        }

        $from = config('mail.from.address');
        $hasFrom = is_string($from) && filter_var($from, FILTER_VALIDATE_EMAIL) !== false;

        // Configuration readiness only; actual delivery must be verified separately.
        $ready = false;
        if ($mailer === 'smtp' && $transport === 'smtp') {
            $host = config('mail.mailers.smtp.host');
            $port = filter_var(config('mail.mailers.smtp.port'), FILTER_VALIDATE_INT);
            $ready = is_string($host) && trim($host) !== ''
                && ! in_array(strtolower(trim($host)), ['localhost', '127.0.0.1', '::1', '[::1]'], true)
                && $port !== false && $port > 0 && $port <= 65535
                && blank(config('mail.mailers.smtp.url'))
                && filled(config('mail.mailers.smtp.username'))
                && filled(config('mail.mailers.smtp.password'));
        } elseif ($mailer === 'resend' && $transport === 'resend') {
            $ready = filled(config('services.resend.key'));
        }

        abort_unless($hasFrom && $ready, 503, 'Registration temporarily unavailable.');
    }

    private function redirectToVerificationNoticeWithMailWarning(): RedirectResponse
    {
        return redirect()
            ->route('verification.notice')
            ->with('status', EmailVerificationDelivery::failureStatus());
    }

    private function handleExistingRegistrationAttempt(Request $request, User $user): RedirectResponse
    {
        if ($user->hasVerifiedEmail() || ! Hash::check((string) $request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => 'このメールアドレスは既に登録されています。ログイン画面からログインしてください。',
            ]);
        }

        $this->verificationSession->remember($request, $user);
        if (! $this->emailVerificationDelivery->send($user, 'repeated_registration')) {
            return $this->redirectToVerificationNoticeWithMailWarning();
        }

        return redirect()->route('verification.notice')->with('status', 'verification-link-requested');
    }
}
