<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;

class EmailVerificationSession
{
    public const PENDING_USER_ID = 'email_verification_pending_user_id';

    public function remember(Request $request, User $user): void
    {
        $request->session()->regenerate(true);
        $request->session()->put(self::PENDING_USER_ID, (int) $user->getKey());
    }

    public function pendingUser(Request $request): ?User
    {
        $id = $request->session()->get(self::PENDING_USER_ID);
        if (! (is_int($id) || (is_string($id) && ctype_digit($id)))) {
            return null;
        }

        return User::query()->whereKey($id)->whereNull('email_verified_at')->first();
    }

    public function consumeMatchingUser(Request $request, User $user): bool
    {
        $pendingUserId = $request->session()->get(self::PENDING_USER_ID);
        $matchesUser = (is_int($pendingUserId) || (is_string($pendingUserId) && ctype_digit($pendingUserId)))
            && (int) $pendingUserId === (int) $user->getKey();

        if ($matchesUser) {
            $this->clear($request);
        }

        return $matchesUser;
    }

    public function clear(Request $request): void
    {
        $request->session()->forget(self::PENDING_USER_ID);
    }
}
