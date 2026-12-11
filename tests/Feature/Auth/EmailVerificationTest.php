<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_verification_screen_can_be_rendered(): void
    {
        $user = User::factory()->unverified()->create();

        $response = $this->actingAs($user)->get('/verify-email');

        $response
            ->assertStatus(200)
            ->assertSee('Verifica tu correo electrónico')
            ->assertSee('Reenviar correo de verificación');
    }

    public function test_email_can_be_verified(): void
    {
        $user = User::factory()->unverified()->create();

        Event::fake();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        $response = $this->actingAs($user)->get($verificationUrl);

        Event::assertDispatched(Verified::class);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $response->assertRedirect(route('dashboard', absolute: false).'?verified=1');
    }

    public function test_email_is_not_verified_with_invalid_hash(): void
    {
        $user = User::factory()->unverified()->create();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1('wrong-email')]
        );

        $this->actingAs($user)->get($verificationUrl);

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_expired_link_shows_safe_recovery_action_for_unverified_user(): void
    {
        $user = User::factory()->unverified()->create();
        $verificationUrl = $this->verificationUrl($user, now()->subMinute());

        $response = $this->actingAs($user)->get($verificationUrl);

        $response->assertForbidden()
            ->assertSee('Este enlace de verificaci')
            ->assertSee('Solicitar un nuevo enlace')
            ->assertDontSee('signature=', false)
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_tampered_link_keeps_signed_url_protection_and_returns_403(): void
    {
        $user = User::factory()->unverified()->create();
        $verificationUrl = $this->verificationUrl($user, now()->addMinutes(60));

        $response = $this->actingAs($user)->get($verificationUrl.'&tampered=1');

        $response->assertForbidden()
            ->assertSee('Este enlace de verificaci')
            ->assertDontSee('tampered=1')
            ->assertDontSee(sha1($user->email));
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_expired_link_for_verified_user_offers_continue_action(): void
    {
        $user = User::factory()->create();
        $verificationUrl = $this->verificationUrl($user, now()->subMinute());

        $this->actingAs($user)->get($verificationUrl)
            ->assertForbidden()
            ->assertSee('Continuar a MediFlow')
            ->assertSee('href="'.route('dashboard').'"', false);
    }

    public function test_expired_link_for_visitor_offers_login_without_disclosing_signature(): void
    {
        $user = User::factory()->unverified()->create();
        $verificationUrl = $this->verificationUrl($user, now()->subMinute());

        $this->get($verificationUrl)
            ->assertForbidden()
            ->assertSee('Iniciar sesi')
            ->assertDontSee('signature=', false)
            ->assertDontSee(sha1($user->email));
    }

    public function test_valid_link_for_visitor_requires_login_before_verification(): void
    {
        $user = User::factory()->unverified()->create();
        $verificationUrl = $this->verificationUrl($user, now()->addMinutes(60));

        $this->get($verificationUrl)->assertRedirect(route('login'));

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_valid_link_for_another_authenticated_user_is_rejected(): void
    {
        $linkOwner = User::factory()->unverified()->create();
        $currentUser = User::factory()->unverified()->create();
        $verificationUrl = $this->verificationUrl($linkOwner, now()->addMinutes(60));

        $this->actingAs($currentUser)->get($verificationUrl)
            ->assertForbidden()
            ->assertSee('Solicitar un nuevo enlace');

        $this->assertFalse($linkOwner->fresh()->hasVerifiedEmail());
        $this->assertFalse($currentUser->fresh()->hasVerifiedEmail());
    }

    public function test_valid_link_remains_idempotent_for_an_already_verified_user(): void
    {
        $user = User::factory()->create();
        $verificationUrl = $this->verificationUrl($user, now()->addMinutes(60));
        Event::fake();

        $this->actingAs($user)->get($verificationUrl)
            ->assertRedirect(route('dashboard', absolute: false).'?verified=1');

        Event::assertNotDispatched(Verified::class);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    private function verificationUrl(User $user, \DateTimeInterface $expiration): string
    {
        return URL::temporarySignedRoute(
            'verification.verify',
            $expiration,
            ['id' => $user->id, 'hash' => sha1($user->email)],
        );
    }
}
