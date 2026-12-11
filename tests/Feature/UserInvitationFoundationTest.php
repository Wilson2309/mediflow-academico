<?php

namespace Tests\Feature;

use App\Exceptions\InvalidUserInvitationException;
use App\Models\AuditLog;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\UserInvitationNotification;
use App\Services\UserInvitationAcceptanceService;
use App\Services\UserInvitationService;
use App\Support\Identity\IssuedUserInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserInvitationFoundationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_authorized_administrator_can_create_an_invitation(): void
    {
        $clinic = Clinic::factory()->create();
        $actor = $this->actorForClinics([$clinic]);

        $this->actingAs($actor)
            ->post(route('user-invitations.store'), $this->payload())
            ->assertRedirect();

        $this->assertDatabaseHas('user_invitations', [
            'clinic_id' => $clinic->id,
            'email' => 'invited@mediflow.test',
        ]);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_raw_token_is_never_persisted_and_only_its_sha256_hash_is_stored(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $issued = $this->issue($actor, [$clinic]);

        $this->assertNotSame($issued->rawToken(), $issued->invitation->token_hash);
        $this->assertSame(hash('sha256', $issued->rawToken()), $issued->invitation->token_hash);
        $this->assertDatabaseMissing('user_invitations', ['token_hash' => $issued->rawToken()]);
    }

    public function test_expiration_uses_the_configured_secure_default(): void
    {
        config(['identity.invitations.expiration_hours' => 48]);
        [$actor, $clinic] = $this->actorAndClinic();
        $issued = $this->issue($actor, [$clinic]);

        $this->assertLessThanOrEqual(1, abs($issued->invitation->expires_at->diffInSeconds(now()->addHours(48), false)));
    }

    public function test_email_is_normalized_before_lookup_and_storage(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $issued = $this->issue($actor, [$clinic], ['email' => '  Invited@MediFlow.Test  ']);

        $this->assertSame('invited@mediflow.test', $issued->invitation->email);
    }

    public function test_super_admin_cannot_be_assigned_as_a_clinical_invitation_role(): void
    {
        [$actor] = $this->actorAndClinic();

        $this->actingAs($actor)
            ->post(route('user-invitations.store'), $this->payload(['role' => 'super_admin']))
            ->assertSessionHasErrors('role');

        $this->assertDatabaseCount('user_invitations', 0);
    }

    public function test_active_membership_prevents_duplicate_invitation(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $existing = $this->userForClinic($clinic, 'recepcionista', 'active', [
            'email' => 'invited@mediflow.test',
        ]);

        try {
            $this->issue($actor, [$clinic]);
            $this->fail('Expected validation exception.');
        } catch (ValidationException $exception) {
            $this->assertSame('El usuario ya tiene acceso a esta clínica.', $exception->errors()['email'][0]);
        }

        $this->assertSame('active', $existing->memberships()->firstOrFail()->membership_status);
        $this->assertDatabaseCount('user_invitations', 0);
    }

    public function test_inactive_membership_is_not_reactivated_by_invitation(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $existing = $this->userForClinic($clinic, 'recepcionista', 'inactive', [
            'email' => 'invited@mediflow.test',
        ]);

        try {
            $this->issue($actor, [$clinic]);
            $this->fail('Expected validation exception.');
        } catch (ValidationException $exception) {
            $this->assertSame('El usuario ya existe en esta clínica pero su acceso está inactivo.', $exception->errors()['email'][0]);
        }

        $this->assertSame('inactive', $existing->memberships()->firstOrFail()->fresh()->membership_status);
        $this->assertDatabaseCount('user_invitations', 0);
    }

    public function test_globally_inactive_user_is_not_reactivated_by_invitation(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $existing = User::factory()->create([
            'email' => 'invited@mediflow.test',
            'status' => 'inactive',
        ]);

        $this->expectException(ValidationException::class);

        try {
            $this->issue($actor, [$clinic]);
        } finally {
            $this->assertSame('inactive', $existing->fresh()->status);
            $this->assertDatabaseCount('user_invitations', 0);
        }
    }

    public function test_only_one_pending_invitation_exists_per_email_and_clinic(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $this->issue($actor, [$clinic]);

        $this->expectException(ValidationException::class);
        $this->issue($actor, [$clinic], ['email' => 'INVITED@MEDIFLOW.TEST']);
    }

    public function test_resend_invalidates_previous_token_and_extends_expiration(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $issued = $this->issue($actor, [$clinic]);
        $oldToken = $issued->rawToken();
        $oldHash = $issued->invitation->token_hash;

        $this->travel(2)->hours();
        $resent = $this->service()->resend($actor, $issued->invitation);

        $this->assertNotSame($oldHash, $resent->invitation->token_hash);
        $this->assertNull($this->service()->findPendingByToken($oldToken));
        $this->assertSame($resent->invitation->id, $this->service()->findPendingByToken($resent->rawToken())?->id);
        $this->assertTrue($resent->invitation->expires_at->greaterThan($issued->invitation->expires_at));
    }

    public function test_resend_notification_waits_for_an_outer_transaction_commit(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $issued = $this->issue($actor, [$clinic]);
        Notification::fake();

        $resent = DB::transaction(function () use ($actor, $issued): IssuedUserInvitation {
            $resent = $this->service()->resend($actor, $issued->invitation);
            Notification::assertNothingSent();

            return $resent;
        });

        Notification::assertSentOnDemand(UserInvitationNotification::class, function (UserInvitationNotification $notification, array $channels, object $notifiable) use ($resent): bool {
            return $notifiable->routeNotificationFor('mail') === $resent->invitation->email
                && str_contains($notification->toMail($notifiable)->actionUrl, $resent->rawToken());
        });
    }

    public function test_resend_notification_is_not_dispatched_when_an_outer_transaction_rolls_back(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $issued = $this->issue($actor, [$clinic]);
        $originalHash = $issued->invitation->token_hash;
        Notification::fake();

        try {
            DB::transaction(function () use ($actor, $issued): void {
                $this->service()->resend($actor, $issued->invitation);
                Notification::assertNothingSent();
                throw new \RuntimeException('rollback outer transaction');
            });
            $this->fail('Expected outer transaction rollback.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('rollback outer transaction', $exception->getMessage());
        }

        Notification::assertNothingSent();
        $this->assertSame($originalHash, $issued->invitation->fresh()->token_hash);
        $this->assertNotNull($this->service()->findPendingByToken($issued->rawToken()));
    }

    public function test_revoke_is_idempotent_and_prevents_acceptance(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $issued = $this->issue($actor, [$clinic]);

        $first = $this->service()->revoke($actor, $issued->invitation);
        $second = $this->service()->revoke($actor, $issued->invitation);

        $this->assertNotNull($first->revoked_at);
        $this->assertSame($first->revoked_at->timestamp, $second->revoked_at->timestamp);
        $this->assertNull($this->service()->findPendingByToken($issued->rawToken()));
        $this->expectException(InvalidUserInvitationException::class);
        $this->acceptanceService()->acceptNew($issued->invitation->id, 'Secure invitation passphrase 2026!');
    }

    public function test_expired_invitation_cannot_be_accepted(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $issued = $this->issue($actor, [$clinic]);
        $issued->invitation->update(['expires_at' => now()->subSecond()]);

        $this->assertNull($this->service()->findPendingByToken($issued->rawToken()));
        $this->expectException(InvalidUserInvitationException::class);
        $this->acceptanceService()->acceptNew($issued->invitation->id, 'Secure invitation passphrase 2026!');
    }

    public function test_accepted_invitation_cannot_be_reused(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $issued = $this->issue($actor, [$clinic]);

        $accepted = $this->acceptanceService()->acceptNew($issued->invitation->id, 'Secure invitation passphrase 2026!');
        $this->assertNotNull($accepted->accepted_at);

        try {
            $this->acceptanceService()->acceptNew($issued->invitation->id, 'Secure invitation passphrase 2026!');
            $this->fail('Expected invalid invitation exception.');
        } catch (InvalidUserInvitationException $exception) {
            $this->assertSame('La invitación ya no es válida o ha expirado.', $exception->getMessage());
        }
    }

    public function test_invalid_invitation_id_uses_the_same_generic_error(): void
    {
        $this->expectException(InvalidUserInvitationException::class);
        $this->expectExceptionMessage('La invitación ya no es válida o ha expirado.');

        $this->acceptanceService()->acceptNew(PHP_INT_MAX, 'Secure invitation passphrase 2026!');
    }

    public function test_foreign_clinic_cannot_be_assigned(): void
    {
        [$actor] = $this->actorAndClinic();
        $foreignClinic = Clinic::factory()->create();

        $this->actingAs($actor)
            ->post(route('user-invitations.store'), $this->payload([
                'clinic_ids' => [$foreignClinic->id],
            ]))
            ->assertSessionHasErrors('clinic_ids');

        $this->assertDatabaseCount('user_invitations', 0);
    }

    public function test_multiclinic_assignments_are_relational_and_explicit(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $actor = $this->actorForClinics([$clinicA, $clinicB]);
        $issued = $this->issue($actor, [$clinicA, $clinicB]);

        $this->assertSame($clinicA->id, $issued->invitation->clinic_id);
        $this->assertNull($issued->invitation->metadata);
        $this->assertEqualsCanonicalizing(
            [$clinicA->id, $clinicB->id],
            $issued->invitation->clinicAssignments->pluck('clinic_id')->all(),
        );
        $this->assertDatabaseCount('user_invitation_clinics', 2);
    }

    public function test_audit_events_never_contain_the_raw_token(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $this->actingAs($actor);
        $issued = $this->issue($actor, [$clinic]);
        $audit = AuditLog::query()->where('action', 'identity.invitation_created')->latest('id')->firstOrFail();
        $serialized = json_encode($audit->toArray(), JSON_THROW_ON_ERROR);

        $this->assertSame('identity', $audit->module);
        $this->assertStringNotContainsString($issued->rawToken(), $serialized);
        $this->assertStringNotContainsString($issued->invitation->token_hash, $serialized);
    }

    public function test_notification_is_dispatched_synchronously_after_commit_and_contains_no_password(): void
    {
        Notification::fake();
        [$actor, $clinic] = $this->actorAndClinic();
        $issued = $this->issue($actor, [$clinic]);

        Notification::assertSentOnDemand(UserInvitationNotification::class, function (UserInvitationNotification $notification, array $channels, object $notifiable) use ($issued): bool {
            $mail = $notification->toMail($notifiable);
            $content = strtolower(json_encode([
                $mail->subject,
                $mail->greeting,
                $mail->introLines,
                $mail->outroLines,
                $mail->actionText,
            ], JSON_THROW_ON_ERROR));

            return $notifiable->routeNotificationFor('mail') === $issued->invitation->email
                && str_contains($mail->actionUrl, $issued->rawToken())
                && ! str_contains($content, 'password')
                && ! str_contains($content, 'contraseña');
        });
    }

    public function test_creation_for_existing_active_user_only_records_identity_reference(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $existing = User::factory()->create([
            'name' => 'Existing User',
            'email' => 'invited@mediflow.test',
            'status' => 'active',
        ]);
        $original = $existing->only(['name', 'email', 'phone', 'status', 'password', 'email_verified_at']);
        $userCount = User::query()->count();

        $issued = $this->issue($actor, [$clinic]);

        $this->assertSame($existing->id, $issued->invitation->existing_user_id);
        $this->assertTrue($issued->invitation->requiresExistingUserAuthentication());
        $this->assertSame($userCount, User::query()->count());
        $this->assertEquals($original, $existing->fresh()->only(['name', 'email', 'phone', 'status', 'password', 'email_verified_at']));
    }

    public function test_existing_user_invitation_requires_the_matching_authenticated_identity(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $existing = User::factory()->create([
            'email' => 'invited@mediflow.test',
            'status' => 'active',
        ]);
        $other = User::factory()->create(['status' => 'active']);
        $issued = $this->issue($actor, [$clinic]);

        foreach ([null, $other] as $candidate) {
            try {
                $this->acceptanceService()->acceptExisting($issued->invitation->id, $candidate);
                $this->fail('Expected invalid invitation exception.');
            } catch (InvalidUserInvitationException $exception) {
                $this->assertSame('La invitación ya no es válida o ha expirado.', $exception->getMessage());
            }
        }

        $accepted = $this->acceptanceService()->acceptExisting($issued->invitation->id, $existing);

        $this->assertNotNull($accepted->accepted_at);
    }

    public function test_acceptance_failure_keeps_invitation_pending_and_rolls_back_user_creation(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $issued = $this->issue($actor, [$clinic]);
        $before = User::query()->count();
        $differentRole = $this->clinicalRole('administrador');
        $issued->invitation->clinicAssignments()->update(['role_id' => $differentRole->id]);

        try {
            $this->acceptanceService()->acceptNew($issued->invitation->id, 'Secure invitation passphrase 2026!');
            $this->fail('Expected invalid invitation exception.');
        } catch (InvalidUserInvitationException $exception) {
            $this->assertSame('La invitación ya no es válida o ha expirado.', $exception->getMessage());
        }

        $this->assertSame($before, User::query()->count());
        $this->assertNull($issued->invitation->fresh()->accepted_at);
        $this->assertNotNull($this->service()->findPendingByToken($issued->rawToken()));
    }

    public function test_request_prohibits_password_token_and_server_owned_ids(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();

        $this->actingAs($actor)
            ->post(route('user-invitations.store'), $this->payload([
                'password' => 'Temporary Password 123',
                'token' => 'client-token',
                'clinic_id' => $clinic->id,
                'role_id' => 999,
            ]))
            ->assertSessionHasErrors(['password', 'token', 'clinic_id', 'role_id']);

        $this->assertDatabaseCount('user_invitations', 0);
    }

    public function test_user_without_users_create_permission_cannot_invite(): void
    {
        $clinic = Clinic::factory()->create();
        $actor = $this->userForClinic($clinic, 'medico', 'active');

        $this->actingAs($actor)
            ->post(route('user-invitations.store'), $this->payload())
            ->assertForbidden();

        $this->assertDatabaseCount('user_invitations', 0);
    }

    public function test_doctor_metadata_uses_a_strict_allowlist(): void
    {
        [$actor, $clinic] = $this->actorAndClinic();
        $issued = $this->issue($actor, [$clinic], [
            'role' => 'medico',
            'license_number' => 'MED-INV-001',
            'doctor_phone' => '0990000000',
            'consultation_fee' => '45.50',
            'doctor_status' => 'active',
            'diagnosis' => 'must not persist',
            'password' => 'must not persist',
        ]);

        $this->assertSame([
            'license_number' => 'MED-INV-001',
            'doctor_phone' => '0990000000',
            'consultation_fee' => '45.50',
            'doctor_status' => 'active',
        ], $issued->invitation->metadata);
        $this->assertArrayNotHasKey('diagnosis', $issued->invitation->metadata);
        $this->assertArrayNotHasKey('password', $issued->invitation->metadata);
    }

    private function acceptanceService(): UserInvitationAcceptanceService
    {
        return app(UserInvitationAcceptanceService::class);
    }

    private function service(): UserInvitationService
    {
        return app(UserInvitationService::class);
    }

    private function issue(User $actor, array $clinics, array $overrides = []): IssuedUserInvitation
    {
        $this->actingAs($actor);
        $this->clinicalRole($overrides['role'] ?? 'recepcionista');

        return $this->service()->create(
            $actor,
            $this->payload($overrides),
            collect($clinics)->map(fn (Clinic $clinic): int => (int) $clinic->id)->all(),
        );
    }

    private function actorAndClinic(): array
    {
        $clinic = Clinic::factory()->create();

        return [$this->actorForClinics([$clinic]), $clinic];
    }

    private function actorForClinics(array $clinics): User
    {
        $permission = Permission::findOrCreate('users.create', 'web');
        $role = Role::findOrCreate('administrador', 'web');
        $role->givePermissionTo($permission);
        $primary = $clinics[0];
        $actor = User::factory()->create([
            'clinic_id' => $primary->id,
            'current_clinic_id' => $primary->id,
            'status' => 'active',
        ]);
        $actor->syncRoles([$role]);

        foreach ($clinics as $clinic) {
            $actor->clinics()->syncWithoutDetaching([
                $clinic->id => [
                    'role_id' => $role->id,
                    'membership_status' => 'active',
                ],
            ]);
        }

        return $actor;
    }

    private function userForClinic(Clinic $clinic, string $roleName, string $membershipStatus, array $overrides = []): User
    {
        $role = $this->clinicalRole($roleName);
        $user = User::factory()->create([
            'clinic_id' => $clinic->id,
            'current_clinic_id' => $clinic->id,
            'status' => 'active',
            ...$overrides,
        ]);
        $user->syncRoles([$role]);
        $user->clinics()->syncWithoutDetaching([
            $clinic->id => [
                'role_id' => $role->id,
                'membership_status' => $membershipStatus,
            ],
        ]);

        return $user;
    }

    private function clinicalRole(string $name): Role
    {
        return Role::findOrCreate($name, 'web');
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Invited User',
            'email' => 'invited@mediflow.test',
            'phone' => '0991234567',
            'role' => 'recepcionista',
            'specialty_id' => null,
            'license_number' => null,
            'doctor_phone' => null,
            'consultation_fee' => null,
            'doctor_status' => null,
        ], $overrides);
    }
}
