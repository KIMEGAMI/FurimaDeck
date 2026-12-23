<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\EmailVerificationSession;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PendingRegistrationVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_notice_resend_and_signed_link_complete_in_same_session(): void
    {
        Notification::fake();
        config(['furimadeck.cutover_enabled' => true]);
        $this->post(route('register'), [
            'name' => 'Test User', 'email' => 'pending@example.test',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!',
            'terms_accepted' => true, 'privacy_accepted' => true,
        ])->assertRedirect(route('verification.notice'));
        $user = User::where('email', 'pending@example.test')->firstOrFail();
        $this->get(route('verification.notice'))->assertOk()->assertSee('認証メールを再送信')
            ->assertDontSee('name="password"', false)->assertDontSee('name="email"', false);
        $this->post(route('verification.send'))->assertRedirect();
        Notification::assertSentToTimes($user, VerifyEmail::class, 2);
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id, 'hash' => sha1($user->email),
        ]);
        $this->get($url)->assertRedirect(route('furimadeck-dashboard', absolute: false).'?verified=1');
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_guest_cannot_resend_for_another_account_using_credentials(): void
    {
        Notification::fake();
        User::factory()->unverified()->create(['email' => 'other@example.test']);
        $this->post(route('verification.send'), ['email' => 'other@example.test', 'password' => 'password'])
            ->assertRedirect();
        Notification::assertNothingSent();
        $this->assertGuest();
    }

    public function test_pending_session_cannot_resend_for_a_different_user(): void
    {
        Notification::fake();
        $pending = User::factory()->unverified()->create();
        $other = User::factory()->unverified()->create();
        $this->withSession([EmailVerificationSession::PENDING_USER_ID => $pending->id])
            ->post(route('verification.send'), ['email' => $other->email])->assertRedirect();
        Notification::assertSentTo($pending, VerifyEmail::class);
        Notification::assertNotSentTo($other, VerifyEmail::class);
    }
}
