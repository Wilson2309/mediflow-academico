<?php

namespace Tests\Feature;

use App\Http\Middleware\MfaSecurityHeaders;
use App\Models\AuditLog;
use App\Models\Clinic;
use App\Models\User;
use App\Services\IdentitySessionService;
use App\Services\MfaService;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use RobThree\Auth\Algorithm;
use RobThree\Auth\Providers\Qr\BaconQrCodeProvider;
use RobThree\Auth\TwoFactorAuth;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MfaEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'identity.mfa.issuer' => 'MediFlow',
            'identity.mfa.digits' => 6,
            'identity.mfa.period' => 30,
            'identity.mfa.window' => 1,
            'identity.mfa.recovery_codes' => 8,
        ]);

        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_mfa_routes_use_required_security_middleware(): void
    {
        $show = Route::getRoutes()->getByName('profile.mfa.show');
        $setup = Route::getRoutes()->getByName('profile.mfa.setup');
        $confirm = Route::getRoutes()->getByName('profile.mfa.confirm');

        foreach ([$show, $setup, $confirm] as $route) {
            $this->assertContains('auth', $route->gatherMiddleware());
            $this->assertContains('verified', $route->gatherMiddleware());
            $this->assertContains(MfaSecurityHeaders::class, $route->gatherMiddleware());
        }

        foreach ([$show, $setup, $confirm] as $route) {
            $this->assertContains(RequirePassword::using(passwordTimeoutSeconds: 1200), $route->gatherMiddleware());
        }

        $this->assertContains('throttle:5,1,mfa-confirm:', $confirm->gatherMiddleware());
    }

    public function test_mfa_management_uses_a_twenty_minute_password_confirmation_window(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => now()->subSeconds(1199)->timestamp])
            ->get(route('profile.mfa.show'))
            ->assertOk();

        $this->withSession(['auth.password_confirmed_at' => now()->subSeconds(1201)->timestamp])
            ->get(route('profile.mfa.show'))
            ->assertRedirect(route('password.confirm'));
    }

    public function test_guest_unverified_and_inactive_users_are_blocked_while_active_verified_user_is_allowed(): void
    {
        $this->get(route('profile.mfa.show'))->assertRedirect(route('login'));

        $unverified = User::factory()->unverified()->create();
        $this->actingAs($unverified)
            ->get(route('profile.mfa.show'))
            ->assertRedirect(route('verification.notice'));

        $inactive = User::factory()->create(['status' => 'inactive']);
        $this->actingAs($inactive)
            ->get(route('profile.mfa.show'))
            ->assertRedirect(route('login'));
        $this->assertGuest();

        $active = User::factory()->create(['status' => 'active']);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->actingAs($active)
            ->get(route('profile.mfa.show'))
            ->assertOk()
            ->assertSee('Añade una segunda capa de seguridad');
    }

    public function test_setup_requires_recent_password_confirmation(): void
    {
        $user = User::factory()->create();
        $this->app['session']->forget('auth.password_confirmed_at');

        $this->actingAs($user)
            ->post(route('profile.mfa.setup'))
            ->assertRedirect(route('password.confirm'));

        $this->assertNull($user->fresh()->two_factor_secret);

        $this->withSession(['auth.password_confirmed_at' => time()])
            ->actingAs($user)
            ->post(route('profile.mfa.setup'))
            ->assertRedirect(route('profile.mfa.show'));

        $this->assertTrue($user->fresh()->hasPendingMfaEnrollment());
    }

    public function test_another_session_cannot_view_or_confirm_a_pending_enrollment_without_password_confirmation(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('profile.mfa.setup'))
            ->assertRedirect(route('profile.mfa.show'));

        $secret = (string) $user->fresh()->two_factor_secret;
        $validCode = $this->validCode($secret);

        $this->app['session']->driver()->flush();
        $this->actingAs($user);

        $this->get(route('profile.mfa.show'))
            ->assertRedirect(route('password.confirm'))
            ->assertDontSee($secret)
            ->assertDontSee('data:image/svg+xml');

        $this->post(route('profile.mfa.confirm'), ['code' => $validCode])
            ->assertRedirect(route('password.confirm'));

        $user->refresh();
        $this->assertTrue($user->hasPendingMfaEnrollment());
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertNull($user->two_factor_recovery_codes);

        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('profile.mfa.show'))
            ->assertOk()
            ->assertSee($secret);

        $this->post(route('profile.mfa.confirm'), ['code' => $validCode])
            ->assertOk();

        $this->assertTrue($user->fresh()->hasMfaEnabled());
    }

    public function test_enrollment_secret_is_encrypted_hidden_and_qr_is_generated_locally(): void
    {
        $user = User::factory()->create(['email' => '  MFA.USER@EXAMPLE.TEST  ']);
        $this->actingAs($user);

        $this->mfa()->startEnrollment($user);
        $user->refresh();
        $plainSecret = (string) $user->two_factor_secret;
        $rawSecret = (string) DB::table('users')->where('id', $user->id)->value('two_factor_secret');
        $uri = $this->mfa()->provisioningUri($user);

        $this->assertNotSame('', $plainSecret);
        $this->assertNotSame($plainSecret, $rawSecret);
        $this->assertStringStartsWith('otpauth://totp/', $uri);
        $this->assertStringContainsString('issuer=MediFlow', $uri);
        $this->assertStringContainsString('mfa.user%40example.test', $uri);
        $this->assertStringNotContainsString('http://', $uri);
        $this->assertStringNotContainsString('https://', $uri);
        $this->assertArrayNotHasKey('two_factor_secret', $user->toArray());
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $user->toArray());
        $this->assertStringNotContainsString('two_factor_secret', $user->toJson());
        $this->assertStringNotContainsString('two_factor_recovery_codes', $user->toJson());

        $this->get(route('profile.mfa.show'))
            ->assertOk()
            ->assertSee('data:image/svg+xml;base64,', false)
            ->assertSee($plainSecret)
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertHeader('Pragma', 'no-cache')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }

    public function test_pending_enrollment_can_regenerate_the_provisional_secret(): void
    {
        $user = User::factory()->create();
        $this->mfa()->startEnrollment($user);
        $originalSecret = $user->fresh()->two_factor_secret;

        $this->withSession(['auth.password_confirmed_at' => time()])
            ->actingAs($user)
            ->post(route('profile.mfa.setup'))
            ->assertRedirect(route('profile.mfa.show'));

        $this->assertNotSame($originalSecret, $user->fresh()->two_factor_secret);
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertNull($user->two_factor_recovery_codes);
    }

    public function test_confirmed_mfa_cannot_be_overwritten_by_setup(): void
    {
        $user = User::factory()->create();
        $this->mfa()->startEnrollment($user);
        $originalSecret = (string) $user->fresh()->two_factor_secret;
        $this->mfa()->confirmEnrollment($user, $this->validCode($originalSecret));

        $this->withSession(['auth.password_confirmed_at' => time()])
            ->actingAs($user)
            ->from(route('profile.mfa.show'))
            ->post(route('profile.mfa.setup'))
            ->assertRedirect(route('profile.mfa.show'))
            ->assertSessionHasErrors('mfa');

        $this->assertSame($originalSecret, $user->fresh()->two_factor_secret);
        $this->assertTrue($user->fresh()->hasMfaEnabled());
    }

    public function test_valid_totp_confirms_mfa_and_recovery_codes_are_shown_once_only(): void
    {
        $user = User::factory()->create(['remember_token' => 'remember-before-mfa']);
        $this->actingAs($user);
        $this->mfa()->startEnrollment($user);
        $secret = (string) $user->fresh()->two_factor_secret;
        $oldSessionId = $this->app['session']->driver()->getId();

        $response = $this->post(route('profile.mfa.confirm'), [
            'code' => $this->validCode($secret),
        ]);
        $session = $this->app['session']->driver();

        $response
            ->assertOk()
            ->assertSee('Esta es la única vez que mostraremos estos códigos.')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

        $recoveryCodes = $this->recoveryCodesFrom($response->getContent());
        $user->refresh();
        $rawRecovery = (string) DB::table('users')->where('id', $user->id)->value('two_factor_recovery_codes');

        $this->assertCount(8, $recoveryCodes);
        $this->assertTrue($user->hasMfaEnabled());
        $this->assertNotNull($user->two_factor_confirmed_at);
        $this->assertNotSame('remember-before-mfa', $user->remember_token);
        $this->assertNotSame($oldSessionId, $session->getId());
        $this->assertSame($user->id, $session->get('identity.mfa_verified_user_id'));
        $this->assertIsInt($session->get('identity.mfa_verified_at'));
        $this->assertCount(8, $user->two_factor_recovery_codes);

        foreach ($recoveryCodes as $index => $plainCode) {
            $this->assertMatchesRegularExpression('/^[A-F0-9]{5}(?:-[A-F0-9]{5}){3}$/', $plainCode);
            $this->assertTrue(Hash::check($plainCode, $user->two_factor_recovery_codes[$index]));
            $this->assertStringNotContainsString($plainCode, $rawRecovery);
            $this->assertStringNotContainsString($plainCode, json_encode($session->all(), JSON_THROW_ON_ERROR));
        }

        $this->get(route('profile.mfa.show'))
            ->assertOk()
            ->assertSee('MFA activada')
            ->assertDontSee($secret)
            ->assertDontSee($recoveryCodes[0]);
    }

    public function test_first_enrollment_targets_profile_without_clinic_assignment(): void
    {
        $user = User::factory()->create([
            'clinic_id' => null,
            'current_clinic_id' => null,
        ]);
        $user->syncRoles([Role::findByName('super_admin', 'web')]);
        $this->mfa()->startEnrollment($user);
        $secret = (string) $user->fresh()->two_factor_secret;
        $this->actingAsWithoutMfaVerification($user);

        $response = $this->post(route('profile.mfa.confirm'), [
            'code' => $this->validCode($secret),
        ]);
        $recoveryCodes = $this->recoveryCodesFrom($response->getContent());

        $response->assertOk()
            ->assertSee('href="'.route('profile.edit', absolute: false).'"', false);
        $this->assertTrue($user->fresh()->hasMfaEnabled());
        $this->assertNull($user->fresh()->clinic_id);
        $this->assertNull($user->fresh()->current_clinic_id);
        $this->assertSame(0, $user->memberships()->count());
        $this->get(route('profile.edit'))
            ->assertOk()
            ->assertDontSee($recoveryCodes[0]);
    }

    public function test_first_enrollment_targets_dashboard_for_clinical_administrator(): void
    {
        $clinic = Clinic::factory()->create(['status' => 'active']);
        $role = Role::findByName('administrador', 'web');
        $user = User::factory()->create([
            'clinic_id' => $clinic->id,
            'current_clinic_id' => $clinic->id,
        ]);
        $user->syncRoles([$role]);
        $user->clinics()->syncWithoutDetaching([
            $clinic->id => [
                'role_id' => $role->id,
                'membership_status' => 'active',
            ],
        ]);
        $this->mfa()->startEnrollment($user);
        $secret = (string) $user->fresh()->two_factor_secret;
        $this->actingAsWithoutMfaVerification($user);

        $response = $this->post(route('profile.mfa.confirm'), [
            'code' => $this->validCode($secret),
        ]);
        $recoveryCodes = $this->recoveryCodesFrom($response->getContent());

        $response->assertOk()
            ->assertSee('href="'.route('dashboard', absolute: false).'"', false);
        $this->assertTrue($user->fresh()->hasMfaEnabled());
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee($recoveryCodes[0]);
    }

    public function test_invalid_totp_and_wrong_format_do_not_confirm_or_create_recovery_codes(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->mfa()->startEnrollment($user);
        $secret = (string) $user->fresh()->two_factor_secret;
        $valid = $this->validCode($secret);
        $invalid = ($valid[0] === '9' ? '0' : '9').substr($valid, 1);

        $this->post(route('profile.mfa.confirm'), ['code' => '12345'])
            ->assertSessionHasErrors('code');
        $this->post(route('profile.mfa.confirm'), ['code' => $invalid])
            ->assertSessionHasErrors('code');

        $user->refresh();
        $this->assertTrue($user->hasPendingMfaEnrollment());
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertNull($user->two_factor_recovery_codes);
        $this->assertSame($secret, $user->two_factor_secret);
    }

    public function test_totp_window_is_limited_to_one_period(): void
    {
        $user = User::factory()->create();
        $this->mfa()->startEnrollment($user);
        $secret = (string) $user->fresh()->two_factor_secret;
        $now = time();

        $this->assertTrue($this->mfa()->verifyTotp($secret, $this->validCode($secret, $now)));
        $this->assertTrue($this->mfa()->verifyTotp($secret, $this->validCode($secret, $now - 30)));
        $this->assertFalse($this->mfa()->verifyTotp($secret, $this->validCode($secret, $now - 60)));
    }

    public function test_confirmation_is_throttled_after_five_attempts(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->mfa()->startEnrollment($user);
        $secret = (string) $user->fresh()->two_factor_secret;
        $valid = $this->validCode($secret);
        $invalid = ($valid[0] === '9' ? '0' : '9').substr($valid, 1);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('profile.mfa.confirm'), ['code' => $invalid])
                ->assertSessionHasErrors('code');
        }

        $this->post(route('profile.mfa.confirm'), ['code' => $valid])
            ->assertTooManyRequests();
        $this->assertTrue($user->fresh()->hasPendingMfaEnrollment());
    }

    public function test_recovery_code_is_consumed_once_and_other_codes_remain(): void
    {
        $user = User::factory()->create();
        $this->mfa()->startEnrollment($user);
        $secret = (string) $user->fresh()->two_factor_secret;
        $codes = $this->mfa()->confirmEnrollment($user, $this->validCode($secret));

        $this->assertSame(8, $this->mfa()->remainingRecoveryCodes($user->fresh()));
        $this->assertTrue($this->mfa()->consumeRecoveryCode($user, $codes[0]));
        $this->assertSame(7, $this->mfa()->remainingRecoveryCodes($user->fresh()));
        $this->assertFalse($this->mfa()->consumeRecoveryCode($user, $codes[0]));
        $this->assertFalse($this->mfa()->consumeRecoveryCode($user, 'FFFFF-FFFFF-FFFFF-FFFFF'));
        $this->assertTrue($this->mfa()->consumeRecoveryCode($user, $codes[1]));
        $this->assertSame(6, $this->mfa()->remainingRecoveryCodes($user->fresh()));
    }

    public function test_confirmation_revokes_other_database_sessions_preserves_current_then_regenerates_it(): void
    {
        config(['session.driver' => 'database', 'session.serialization' => 'json']);
        $this->app['session']->forgetDrivers();
        $user = User::factory()->create(['remember_token' => 'remember-before']);
        $this->mfa()->startEnrollment($user);
        $secret = (string) $user->fresh()->two_factor_secret;
        $this->withSession(['auth.password_confirmed_at' => time()])->actingAs($user);
        $currentSessionId = $this->app['session']->driver()->getId();

        DB::table('sessions')->insert([
            [
                'id' => $currentSessionId,
                'user_id' => $user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'MFA test',
                'payload' => base64_encode('{}'),
                'last_activity' => time(),
            ],
            [
                'id' => 'other-mfa-session',
                'user_id' => $user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'Other session',
                'payload' => base64_encode('{}'),
                'last_activity' => time(),
            ],
        ]);

        $response = $this->post(route('profile.mfa.confirm'), ['code' => $this->validCode($secret)]);

        $this->assertSame(200, $response->status(), 'Redirect location: '.(string) $response->headers->get('Location'));
        $session = $this->app['session']->driver();
        $newSessionId = $session->getId();
        $this->assertNotSame($currentSessionId, $newSessionId);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-mfa-session']);
        $this->assertDatabaseMissing('sessions', ['id' => $currentSessionId]);
        $this->assertDatabaseHas('sessions', ['id' => $newSessionId, 'user_id' => $user->id]);
        $this->assertSame($user->id, $session->get('identity.mfa_verified_user_id'));
        $this->assertNotSame('remember-before', $user->fresh()->remember_token);
    }

    public function test_enable_rolls_back_all_database_security_changes_when_audit_fails(): void
    {
        config(['session.driver' => 'database', 'session.serialization' => 'json']);
        $this->app['session']->forgetDrivers();

        $user = User::factory()->create(['remember_token' => 'remember-before-rollback']);
        $this->mfa()->startEnrollment($user);
        $secret = (string) $user->fresh()->two_factor_secret;
        $this->withSession(['auth.password_confirmed_at' => time()])->actingAs($user);
        $currentSessionId = $this->app['session']->driver()->getId();

        DB::table('sessions')->insert([
            [
                'id' => $currentSessionId,
                'user_id' => $user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'MFA rollback test',
                'payload' => base64_encode('{}'),
                'last_activity' => time(),
            ],
            [
                'id' => 'other-mfa-rollback-session',
                'user_id' => $user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'Other rollback session',
                'payload' => base64_encode('{}'),
                'last_activity' => time(),
            ],
        ]);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER reject_mfa_enabled_audit
            BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'identity.mfa_enabled'
            BEGIN
                SELECT RAISE(ABORT, 'forced mfa audit failure');
            END
        SQL);

        try {
            $this->withoutExceptionHandling()
                ->post(route('profile.mfa.confirm'), [
                    'code' => $this->validCode($secret),
                ]);

            $this->fail('The MFA enable operation should have failed.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('No se pudo registrar la activacion de MFA.', $exception->getMessage());
        }

        $user->refresh();
        $this->assertTrue($user->hasPendingMfaEnrollment());
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertNull($user->two_factor_recovery_codes);
        $this->assertSame('remember-before-rollback', $user->remember_token);
        $this->assertDatabaseHas('sessions', ['id' => $currentSessionId]);
        $this->assertDatabaseHas('sessions', ['id' => 'other-mfa-rollback-session']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'identity.mfa_enabled']);
        $this->assertNull($this->app['session']->driver()->get('identity.mfa_verified_user_id'));
        $this->assertNull($this->app['session']->driver()->get('identity.mfa_verified_at'));
    }

    public function test_identity_session_service_excludes_the_current_database_session(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create();
        DB::table('sessions')->insert([
            ['id' => 'current', 'user_id' => $user->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()],
            ['id' => 'other', 'user_id' => $user->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()],
        ]);

        $revoked = app(IdentitySessionService::class)->revokeOtherSessions($user, 'current');

        $this->assertSame(1, $revoked);
        $this->assertDatabaseHas('sessions', ['id' => 'current']);
        $this->assertDatabaseMissing('sessions', ['id' => 'other']);
    }

    public function test_mfa_audit_events_do_not_contain_sensitive_material(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->mfa()->startEnrollment($user);
        $secret = (string) $user->fresh()->two_factor_secret;
        $otp = $this->validCode($secret);
        $response = $this->post(route('profile.mfa.confirm'), ['code' => $otp]);
        $codes = $this->recoveryCodesFrom($response->getContent());

        $this->assertDatabaseHas('audit_logs', ['action' => 'identity.mfa_enrollment_started']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'identity.mfa_enabled']);
        $serialized = AuditLog::query()
            ->whereIn('action', ['identity.mfa_enrollment_started', 'identity.mfa_enabled'])
            ->get()
            ->toJson();

        $this->assertStringNotContainsString($secret, $serialized);
        $this->assertStringNotContainsString($otp, $serialized);
        $this->assertStringNotContainsString('otpauth', strtolower($serialized));
        $this->assertStringNotContainsString($codes[0], $serialized);
        $this->assertStringNotContainsString($user->two_factor_recovery_codes[0], $serialized);
        $this->assertStringNotContainsString('password', strtolower($serialized));
    }

    public function test_profile_displays_only_the_safe_mfa_status(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Autenticación de dos factores')
            ->assertSee('No configurada');

        $this->mfa()->startEnrollment($user);
        $user->refresh();
        $secret = (string) $user->fresh()->two_factor_secret;
        $this->get(route('profile.edit'))
            ->assertSee('Configuración pendiente')
            ->assertDontSee($secret);

        $this->mfa()->confirmEnrollment($user, $this->validCode($secret));
        $user->refresh();
        $this->get(route('profile.edit'))
            ->assertSee('Activada')
            ->assertDontSee($secret)
            ->assertDontSee($user->fresh()->two_factor_recovery_codes[0]);
    }

    private function mfa(): MfaService
    {
        return app(MfaService::class);
    }

    private function validCode(string $secret, ?int $time = null): string
    {
        return $this->engine()->getCode($secret, $time);
    }

    private function engine(): TwoFactorAuth
    {
        return new TwoFactorAuth(
            qrcodeprovider: new BaconQrCodeProvider(format: 'svg'),
            issuer: 'MediFlow',
            digits: 6,
            period: 30,
            algorithm: Algorithm::Sha1,
        );
    }

    /** @return array<int, string> */
    private function recoveryCodesFrom(string $html): array
    {
        preg_match_all('/<code[^>]*data-recovery-code[^>]*>([^<]+)<\/code>/', $html, $matches);

        return array_map('trim', $matches[1]);
    }
}
