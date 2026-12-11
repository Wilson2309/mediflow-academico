<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\ClinicMembership;
use App\Models\Prescription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get('/profile');

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => 'test@example.com',
                'current_password' => 'password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_user_can_delete_their_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->delete('/profile', [
                'password' => 'password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/');

        $this->assertGuest();
        $this->assertNull($user->fresh());
    }

    public function test_correct_password_must_be_provided_to_delete_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from('/profile')
            ->delete('/profile', [
                'password' => 'wrong-password',
            ]);

        $response
            ->assertSessionHasErrorsIn('userDeletion', 'password')
            ->assertRedirect('/profile');

        $this->assertNotNull($user->fresh());
    }

    public function test_single_active_clinic_membership_administrator_cannot_delete_account(): void
    {
        $clinic = $this->clinic();
        $user = $this->user();
        $this->attachMembership($user, $clinic, $this->role('administrador'));

        $this->deleteProfile($user)
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrorsIn('userDeletion', 'password');

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('clinic_user', ['user_id' => $user->id, 'clinic_id' => $clinic->id]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_deleting_administrator_is_allowed_when_another_valid_administrator_exists(): void
    {
        $clinic = $this->clinic();
        $administrator = $this->role('administrador');
        $deletingUser = $this->user();
        $remainingUser = $this->user();
        $this->attachMembership($deletingUser, $clinic, $administrator);
        $this->attachMembership($remainingUser, $clinic, $administrator);

        $this->deleteProfile($deletingUser)->assertRedirect('/');

        $this->assertGuest();
        $this->assertNull($deletingUser->fresh());
        $this->assertDatabaseHas('users', ['id' => $remainingUser->id, 'status' => 'active']);
        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $remainingUser->id,
            'clinic_id' => $clinic->id,
            'role_id' => $administrator->id,
            'membership_status' => 'active',
        ]);
    }

    public function test_global_administrator_role_does_not_make_medico_membership_a_clinical_administrator(): void
    {
        $clinic = $this->clinic();
        $user = $this->user();
        $user->assignRole($this->role('administrador'));
        $this->attachMembership($user, $clinic, $this->role('medico'));

        $this->deleteProfile($user)->assertRedirect('/');

        $this->assertNull($user->fresh());
    }

    public function test_administrator_membership_without_global_role_blocks_deletion(): void
    {
        $clinic = $this->clinic();
        $user = $this->user();
        $this->attachMembership($user, $clinic, $this->role('administrador'));

        $this->deleteProfile($user)
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrorsIn('userDeletion', 'password');

        $this->assertNotNull($user->fresh());
    }

    public function test_global_administrator_with_medico_membership_does_not_count_as_replacement(): void
    {
        $clinic = $this->clinic();
        $administrator = $this->role('administrador');
        $deletingUser = $this->user();
        $globalAdministrator = $this->user();
        $globalAdministrator->assignRole($administrator);
        $this->attachMembership($deletingUser, $clinic, $administrator);
        $this->attachMembership($globalAdministrator, $clinic, $this->role('medico'));

        $this->deleteProfile($deletingUser)
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrorsIn('userDeletion', 'password');

        $this->assertNotNull($deletingUser->fresh());
    }

    public function test_inactive_global_administrator_does_not_count_as_replacement(): void
    {
        $clinic = $this->clinic();
        $administrator = $this->role('administrador');
        $deletingUser = $this->user();
        $inactiveUser = $this->user(['status' => 'inactive']);
        $this->attachMembership($deletingUser, $clinic, $administrator);
        $this->attachMembership($inactiveUser, $clinic, $administrator);

        $this->deleteProfile($deletingUser)
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrorsIn('userDeletion', 'password');

        $this->assertNotNull($deletingUser->fresh());
    }

    public function test_pending_or_inactive_administrator_membership_does_not_count_as_replacement(): void
    {
        foreach (['pending', 'inactive'] as $membershipStatus) {
            $clinic = $this->clinic();
            $administrator = $this->role('administrador');
            $deletingUser = $this->user();
            $otherUser = $this->user();
            $this->attachMembership($deletingUser, $clinic, $administrator);
            $this->attachMembership($otherUser, $clinic, $administrator, $membershipStatus);

            $this->deleteProfile($deletingUser)
                ->assertRedirect(route('profile.edit'))
                ->assertSessionHasErrorsIn('userDeletion', 'password');

            $this->assertNotNull($deletingUser->fresh());
        }
    }

    public function test_administrator_role_with_non_web_guard_does_not_count_as_replacement(): void
    {
        $clinic = $this->clinic();
        $deletingUser = $this->user();
        $otherUser = $this->user();
        $this->attachMembership($deletingUser, $clinic, $this->role('administrador'));
        $this->attachMembership($otherUser, $clinic, $this->role('administrador', 'api'));

        $this->deleteProfile($deletingUser)
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrorsIn('userDeletion', 'password');

        $this->assertNotNull($deletingUser->fresh());
    }

    public function test_administrator_in_another_clinic_does_not_count_as_replacement(): void
    {
        $clinicA = $this->clinic();
        $clinicB = $this->clinic();
        $administrator = $this->role('administrador');
        $deletingUser = $this->user();
        $otherUser = $this->user();
        $this->attachMembership($deletingUser, $clinicA, $administrator);
        $this->attachMembership($otherUser, $clinicB, $administrator);

        $this->deleteProfile($deletingUser)
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrorsIn('userDeletion', 'password');

        $this->assertNotNull($deletingUser->fresh());
    }

    public function test_deletion_is_blocked_when_user_is_last_administrator_in_any_active_clinic(): void
    {
        $clinicA = $this->clinic();
        $clinicB = $this->clinic();
        $administrator = $this->role('administrador');
        $deletingUser = $this->user();
        $replacementInA = $this->user();
        $this->attachMembership($deletingUser, $clinicA, $administrator);
        $this->attachMembership($deletingUser, $clinicB, $administrator);
        $this->attachMembership($replacementInA, $clinicA, $administrator);

        $this->deleteProfile($deletingUser)
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrorsIn('userDeletion', 'password');

        $this->assertDatabaseHas('users', ['id' => $deletingUser->id]);
        $this->assertDatabaseHas('clinic_user', ['user_id' => $deletingUser->id, 'clinic_id' => $clinicA->id]);
        $this->assertDatabaseHas('clinic_user', ['user_id' => $deletingUser->id, 'clinic_id' => $clinicB->id]);
    }

    public function test_deletion_is_allowed_when_each_active_clinic_has_another_administrator(): void
    {
        $clinicA = $this->clinic();
        $clinicB = $this->clinic();
        $administrator = $this->role('administrador');
        $deletingUser = $this->user();
        $replacementInA = $this->user();
        $replacementInB = $this->user();
        $this->attachMembership($deletingUser, $clinicA, $administrator);
        $this->attachMembership($deletingUser, $clinicB, $administrator);
        $this->attachMembership($replacementInA, $clinicA, $administrator);
        $this->attachMembership($replacementInB, $clinicB, $administrator);

        $this->deleteProfile($deletingUser)->assertRedirect('/');

        $this->assertNull($deletingUser->fresh());
        $this->assertDatabaseHas('clinic_user', ['user_id' => $replacementInA->id, 'clinic_id' => $clinicA->id]);
        $this->assertDatabaseHas('clinic_user', ['user_id' => $replacementInB->id, 'clinic_id' => $clinicB->id]);
    }

    public function test_administrator_membership_in_inactive_clinic_does_not_block_deletion(): void
    {
        $clinic = $this->clinic('inactive');
        $user = $this->user();
        $this->attachMembership($user, $clinic, $this->role('administrador'));

        $this->deleteProfile($user)->assertRedirect('/');

        $this->assertNull($user->fresh());
    }

    public function test_pending_or_inactive_own_administrator_membership_does_not_block_deletion(): void
    {
        foreach (['pending', 'inactive'] as $membershipStatus) {
            $clinic = $this->clinic();
            $user = $this->user();
            $this->attachMembership($user, $clinic, $this->role('administrador'), $membershipStatus);

            $this->deleteProfile($user)->assertRedirect('/');

            $this->assertNull($user->fresh());
        }
    }

    public function test_super_admin_with_clinical_administrator_membership_has_no_bypass(): void
    {
        $clinic = $this->clinic();
        $user = $this->user(['email' => 'super-admin-profile@example.test']);
        $user->assignRole($this->role('super_admin'));
        $this->attachMembership($user, $clinic, $this->role('administrador'));

        $this->deleteProfile($user)
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrorsIn('userDeletion', 'password');

        $this->assertNotNull($user->fresh());
    }

    public function test_signed_prescription_attribution_returns_controlled_deactivation_response_after_administrator_check(): void
    {
        $clinic = $this->clinic();
        $user = $this->user();
        $this->attachMembership($user, $clinic, $this->role('medico'));
        Prescription::factory()->create(['signed_by_user_id' => $user->id]);

        $this->actingAs($user)
            ->deleteJson(route('profile.destroy'), ['password' => 'password'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'USER_REQUIRES_DEACTIVATION');

        $this->assertNotNull($user->fresh());
    }

    public function test_incorrect_password_blocks_before_clinical_administrator_checks(): void
    {
        $clinic = $this->clinic();
        $user = $this->user();
        $this->attachMembership($user, $clinic, $this->role('administrador'));

        $this->actingAs($user)
            ->from(route('profile.edit'))
            ->delete(route('profile.destroy'), ['password' => 'wrong-password'])
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrorsIn('userDeletion', 'password');

        $this->assertNotNull($user->fresh());
    }

    public function test_primary_administrator_account_remains_protected_independently_of_memberships(): void
    {
        $user = $this->user(['email' => 'administracion-protegida@example.test']);
        $this->attachMembership($user, $this->clinic(), $this->role('medico'));

        $this->deleteProfile($user)
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrorsIn('userDeletion', 'password');

        $this->assertNotNull($user->fresh());
    }

    private function clinic(string $status = 'active'): Clinic
    {
        return Clinic::factory()->create(['status' => $status]);
    }

    private function user(array $attributes = []): User
    {
        return User::factory()->create($attributes);
    }

    private function role(string $name, string $guardName = 'web'): Role
    {
        return Role::findOrCreate($name, $guardName);
    }

    private function attachMembership(User $user, Clinic $clinic, Role $role, string $membershipStatus = 'active'): ClinicMembership
    {
        $user->clinics()->syncWithoutDetaching([
            $clinic->id => [
                'role_id' => $role->id,
                'membership_status' => $membershipStatus,
            ],
        ]);

        return ClinicMembership::query()
            ->where('user_id', $user->id)
            ->where('clinic_id', $clinic->id)
            ->firstOrFail();
    }

    private function deleteProfile(User $user): TestResponse
    {
        return $this->actingAs($user)
            ->from(route('profile.edit'))
            ->delete(route('profile.destroy'), ['password' => 'password']);
    }
}
