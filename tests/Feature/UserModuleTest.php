<?php

namespace Tests\Feature;

use App\Http\Controllers\UserController;
use App\Models\Clinic;
use App\Models\ClinicMembership;
use App\Models\Doctor;
use App\Models\Prescription;
use App\Models\Specialty;
use App\Models\User;
use App\Models\UserInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['administrador', 'medico', 'recepcionista', 'caja_finanzas'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function test_guest_cannot_access_users_module(): void
    {
        $this->get(route('users.index'))->assertRedirect(route('login', absolute: false));
    }

    public function test_authenticated_user_can_view_users_index(): void
    {
        $user = $this->userForClinic(Clinic::factory()->create());
        $this->actingAs($user)->get(route('users.index'))->assertOk()->assertSee('Usuarios y Roles');
    }

    public function test_only_users_from_authenticated_users_clinic_are_shown(): void
    {
        $clinic = Clinic::factory()->create();
        $otherClinic = Clinic::factory()->create();
        $own = $this->userForClinic($clinic, overrides: ['name' => 'Usuario Visible']);
        $other = $this->userForClinic($otherClinic, overrides: ['name' => 'Usuario Oculto']);

        $this->actingAs($this->userForClinic($clinic))
            ->get(route('users.index'))->assertOk()->assertSee($own->name)->assertDontSee($other->name);
    }

    public function test_authenticated_user_can_invite_user(): void
    {
        $clinic = Clinic::factory()->create();
        $email = 'nuevo@mediflow.test';

        $this->actingAs($this->userForClinic($clinic))
            ->post(route('users.store'), $this->validPayload(['email' => $email]))
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('success', 'Invitación enviada correctamente.');

        $this->assertDatabaseHas('user_invitations', [
            'clinic_id' => $clinic->id,
            'email' => $email,
        ]);
        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    public function test_users_store_rejects_client_owned_clinic_id(): void
    {
        $clinic = Clinic::factory()->create();
        $otherClinic = Clinic::factory()->create();
        $email = 'clinica@mediflow.test';

        $this->actingAs($this->userForClinic($clinic))->post(route('users.store'), [
            ...$this->validPayload(['email' => $email]),
            'clinic_id' => $otherClinic->id,
        ])->assertSessionHasErrors('clinic_id');

        $this->assertDatabaseMissing('user_invitations', ['email' => $email]);
        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    public function test_selected_role_is_assigned_to_invitation(): void
    {
        $clinic = Clinic::factory()->create();
        $email = 'medico@mediflow.test';
        $role = Role::findOrCreate('medico', 'web');

        $this->actingAs($this->userForClinic($clinic))
            ->post(route('users.store'), $this->validPayload(['email' => $email, 'role' => 'medico']))
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseHas('user_invitations', [
            'email' => $email,
            'role_id' => $role->id,
        ]);
        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    public function test_inviting_non_medical_user_does_not_create_user_or_doctor(): void
    {
        $clinic = Clinic::factory()->create();
        $email = 'recepcionista.sin.doctor@mediflow.test';

        $this->actingAs($this->userForClinic($clinic))
            ->post(route('users.store'), $this->validPayload(['email' => $email, 'role' => 'recepcionista']))
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseHas('user_invitations', ['email' => $email]);
        $this->assertDatabaseMissing('users', ['email' => $email]);
        $this->assertSame(0, Doctor::query()->where('clinic_id', $clinic->id)->count());
    }

    public function test_invite_form_shows_only_invitation_and_active_medical_fields(): void
    {
        $clinic = Clinic::factory()->create();
        $activeSpecialty = Specialty::factory()->create(['name' => 'Especialidad Activa', 'status' => 'active']);
        $inactiveSpecialty = Specialty::factory()->create(['name' => 'Especialidad Inactiva', 'status' => 'inactive']);

        $this->actingAs($this->userForClinic($clinic))
            ->get(route('users.create'))
            ->assertOk()
            ->assertSee('Invitar usuario')
            ->assertSee('Enviar invitación')
            ->assertSee('Perfil médico')
            ->assertSee('name="specialty_id"', escape: false)
            ->assertSee('name="doctor_status"', escape: false)
            ->assertDontSee('name="password"', escape: false)
            ->assertDontSee('name="password_confirmation"', escape: false)
            ->assertDontSee('name="status"', escape: false)
            ->assertSee($activeSpecialty->name)
            ->assertDontSee($inactiveSpecialty->name);
    }

    public function test_inviting_medical_user_stores_metadata_without_creating_doctor(): void
    {
        $clinic = Clinic::factory()->create();
        $specialty = Specialty::factory()->create();
        $email = 'perfil.medico@mediflow.test';

        $this->actingAs($this->userForClinic($clinic))
            ->post(route('users.store'), $this->validPayload([
                'email' => $email,
                'role' => 'medico',
                'specialty_id' => $specialty->id,
                'license_number' => 'USR-MED-001',
                'doctor_phone' => '0987654321',
                'consultation_fee' => '85.50',
                'doctor_status' => 'active',
            ]))->assertRedirect(route('users.index'));

        $invitation = UserInvitation::query()->where('email', $email)->firstOrFail();
        $this->assertSame($specialty->id, $invitation->metadata['specialty_id']);
        $this->assertSame('USR-MED-001', $invitation->metadata['license_number']);
        $this->assertDatabaseMissing('users', ['email' => $email]);
        $this->assertSame(0, Doctor::query()->where('clinic_id', $clinic->id)->count());
    }

    public function test_authenticated_user_can_view_user_detail(): void
    {
        $clinic = Clinic::factory()->create();
        $target = $this->userForClinic($clinic, overrides: ['name' => 'Detalle Usuario']);
        $this->actingAs($this->userForClinic($clinic))->get(route('users.show', $target))->assertOk()->assertSee($target->name);
    }

    public function test_user_cannot_view_user_from_another_clinic(): void
    {
        [$actor, $target] = $this->userAndOtherClinicUser();
        $this->actingAs($actor)->get(route('users.show', $target))->assertForbidden();
    }

    public function test_authenticated_user_can_open_edit_form(): void
    {
        $clinic = Clinic::factory()->create();
        $target = $this->userForClinic($clinic, overrides: ['name' => 'Usuario Editable']);
        $this->actingAs($this->userForClinic($clinic))
            ->get(route('users.edit', $target))
            ->assertOk()
            ->assertSee('Editar acceso clínico')
            ->assertSee('Estado de acceso en esta clínica')
            ->assertSee('name="membership_status"', escape: false)
            ->assertDontSee('name="name"', escape: false)
            ->assertDontSee('name="email"', escape: false)
            ->assertDontSee('name="phone"', escape: false)
            ->assertDontSee('name="password"', escape: false);
    }

    public function test_user_cannot_edit_user_from_another_clinic(): void
    {
        [$actor, $target] = $this->userAndOtherClinicUser();
        $this->actingAs($actor)->get(route('users.edit', $target))->assertForbidden();
    }

    public function test_administrator_cannot_change_global_identity_fields(): void
    {
        $clinic = Clinic::factory()->create();
        $target = $this->userForClinic($clinic, 'recepcionista', [
            'name' => 'Identidad Original',
            'email' => 'identidad.original@mediflow.test',
            'phone' => '0991111111',
            'password' => Hash::make('Original123'),
            'status' => 'active',
        ]);
        $original = $target->only(['name', 'email', 'phone', 'password', 'status']);

        $this->actingAs($this->userForClinic($clinic))
            ->put(route('users.update', $target), $this->validUpdatePayload($target, [
                'name' => 'Identidad Alterada',
                'email' => 'identidad.alterada@mediflow.test',
                'phone' => '0999999999',
                'password' => 'NuevaClave123',
                'password_confirmation' => 'NuevaClave123',
                'status' => 'inactive',
            ]))
            ->assertSessionHasErrors(['name', 'email', 'phone', 'password', 'password_confirmation', 'status']);

        $target->refresh();
        $this->assertSame($original['name'], $target->name);
        $this->assertSame($original['email'], $target->email);
        $this->assertSame($original['phone'], $target->phone);
        $this->assertSame($original['password'], $target->password);
        $this->assertSame($original['status'], $target->status);
    }

    public function test_inactivating_membership_only_affects_active_clinic_and_preserves_global_identity(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $receptionistRole = Role::firstOrCreate(['name' => 'recepcionista', 'guard_name' => 'web']);
        $cashierRole = Role::firstOrCreate(['name' => 'caja_finanzas', 'guard_name' => 'web']);
        $administrator = $this->userForClinic($clinicA, 'administrador');
        $target = $this->userForClinic($clinicA, 'recepcionista', [
            'name' => 'Identidad Compartida',
            'email' => 'identidad.compartida@mediflow.test',
            'phone' => '0982222222',
            'password' => Hash::make('Original123'),
            'status' => 'active',
        ]);
        $target->clinics()->attach($clinicB->id, [
            'role_id' => $cashierRole->id,
            'membership_status' => 'active',
        ]);
        $original = $target->only(['name', 'email', 'phone', 'password', 'status']);

        $this->actingAs($administrator)
            ->put(route('users.update', $target), $this->validUpdatePayload($target, [
                'membership_status' => 'inactive',
            ]))
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $target->id,
            'clinic_id' => $clinicA->id,
            'role_id' => $receptionistRole->id,
            'membership_status' => 'inactive',
        ]);
        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $target->id,
            'clinic_id' => $clinicB->id,
            'role_id' => $cashierRole->id,
            'membership_status' => 'active',
        ]);
        $this->assertDatabaseHas('users', ['id' => $target->id, ...$original]);
    }

    public function test_updating_shared_user_from_one_clinic_preserves_other_clinic_membership(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $administrator = $this->userForClinic($clinicA, 'administrador');
        $administrator->clinics()->sync([$clinicA->id]);

        $target = $this->userForClinic($clinicA, 'recepcionista');
        $target->clinics()->sync([$clinicA->id, $clinicB->id]);

        $this->actingAs($administrator)
            ->put(route('users.update', $target), $this->validUpdatePayload($target, [
                'clinic_ids' => [$clinicA->id],
            ]))
            ->assertRedirect(route('users.show', $target));

        $this->assertDatabaseHas('clinic_user', ['user_id' => $target->id, 'clinic_id' => $clinicA->id]);
        $this->assertDatabaseHas('clinic_user', ['user_id' => $target->id, 'clinic_id' => $clinicB->id]);
    }

    public function test_changing_shared_user_role_only_updates_current_clinic_membership(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $administratorRole = Role::firstOrCreate(['name' => 'administrador', 'guard_name' => 'web']);
        $receptionist = Role::firstOrCreate(['name' => 'recepcionista', 'guard_name' => 'web']);
        $cashier = Role::firstOrCreate(['name' => 'caja_finanzas', 'guard_name' => 'web']);
        $medical = Role::firstOrCreate(['name' => 'medico', 'guard_name' => 'web']);
        $administrator = $this->userForClinic($clinicA, 'administrador');
        $administrator->clinics()->syncWithoutDetaching([
            $clinicA->id => ['role_id' => $administratorRole->id, 'membership_status' => 'active'],
        ]);
        $target = $this->userForClinic($clinicA, 'recepcionista');
        $target->clinics()->syncWithoutDetaching([
            $clinicA->id => ['role_id' => $receptionist->id, 'membership_status' => 'active'],
            $clinicB->id => ['role_id' => $cashier->id, 'membership_status' => 'active'],
        ]);
        $administrator->forceFill(['current_clinic_id' => $clinicA->id])->save();

        $beforeMembershipB = ClinicMembership::query()
            ->where('user_id', $target->id)
            ->where('clinic_id', $clinicB->id)
            ->firstOrFail();
        $beforeMembershipBUpdatedAt = $beforeMembershipB->getRawOriginal('updated_at');

        $this->actingAs($administrator)
            ->put(route('users.update', $target), $this->validUpdatePayload($target, [
                'role' => 'medico',
                'license_number' => 'USR-SHARED-MED',
                'consultation_fee' => '60.00',
                'doctor_status' => 'active',
                'clinic_ids' => [$clinicA->id],
            ]))
            ->assertRedirect(route('users.show', $target));

        $membershipA = ClinicMembership::query()
            ->where('user_id', $target->id)
            ->where('clinic_id', $clinicA->id)
            ->firstOrFail();
        $membershipB = ClinicMembership::query()
            ->where('user_id', $target->id)
            ->where('clinic_id', $clinicB->id)
            ->firstOrFail();

        $this->assertSame($medical->id, $membershipA->role_id);
        $this->assertSame($cashier->id, $membershipB->role_id);
        $this->assertSame('active', $membershipB->membership_status);
        $this->assertSame($beforeMembershipBUpdatedAt, $membershipB->getRawOriginal('updated_at'));
    }

    public function test_empty_password_does_not_change_existing_password(): void
    {
        $clinic = Clinic::factory()->create();
        $target = $this->userForClinic($clinic, overrides: ['password' => Hash::make('Original123')]);
        $originalHash = $target->password;

        $this->actingAs($this->userForClinic($clinic))->put(route('users.update', $target), $this->validUpdatePayload($target, ['password' => '', 'password_confirmation' => '']));
        $this->assertSame($originalHash, $target->refresh()->password);
    }

    public function test_provided_password_is_rejected_and_does_not_change_existing_password(): void
    {
        $clinic = Clinic::factory()->create();
        $target = $this->userForClinic($clinic, overrides: ['password' => Hash::make('Original123')]);
        $originalHash = $target->password;

        $this->actingAs($this->userForClinic($clinic))
            ->put(route('users.update', $target), $this->validUpdatePayload($target, [
                'password' => 'NuevaClave123',
                'password_confirmation' => 'NuevaClave123',
            ]))
            ->assertSessionHasErrors(['password', 'password_confirmation']);

        $this->assertSame($originalHash, $target->refresh()->password);
    }

    public function test_role_change_updates_membership_without_changing_global_role(): void
    {
        $clinic = Clinic::factory()->create();
        $target = $this->userForClinic($clinic, 'recepcionista');
        $cashierRole = Role::firstOrCreate(['name' => 'caja_finanzas', 'guard_name' => 'web']);
        $this->actingAs($this->userForClinic($clinic))
            ->put(route('users.update', $target), $this->validUpdatePayload($target, ['role' => 'caja_finanzas']))
            ->assertRedirect(route('users.show', $target));

        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $target->id,
            'clinic_id' => $clinic->id,
            'role_id' => $cashierRole->id,
            'membership_status' => 'active',
        ]);
        $this->assertTrue($target->refresh()->hasRole('recepcionista'));
        $this->assertFalse($target->hasRole('caja_finanzas'));
    }

    public function test_updating_medical_user_does_not_mutate_professional_profile(): void
    {
        $clinic = Clinic::factory()->create();
        $target = $this->userForClinic($clinic, 'medico');
        $doctor = Doctor::factory()->create(['clinic_id' => $clinic->id, 'user_id' => $target->id]);
        $specialty = Specialty::factory()->create();
        $snapshot = $doctor->fresh()->getRawOriginal();

        $this->actingAs($this->userForClinic($clinic))->put(route('users.update', $target), $this->validUpdatePayload($target, [
            'specialty_id' => $specialty->id,
            'license_number' => 'USR-MED-UPD',
            'doctor_phone' => '0911111111',
            'consultation_fee' => '120.75',
            'doctor_status' => 'inactive',
        ]))->assertRedirect(route('users.show', $target));

        $this->assertSame($snapshot, $doctor->fresh()->getRawOriginal());
    }

    public function test_changing_regular_user_to_medical_role_does_not_create_doctor(): void
    {
        $clinic = Clinic::factory()->create();
        $target = $this->userForClinic($clinic, 'recepcionista');

        $this->actingAs($this->userForClinic($clinic))->put(route('users.update', $target), $this->validUpdatePayload($target, [
            'role' => 'medico',
            'license_number' => 'USR-ROLE-MED',
            'consultation_fee' => '60.00',
            'doctor_status' => 'active',
        ]))->assertRedirect(route('users.show', $target));

        $medicalRole = Role::findByName('medico', 'web');
        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $target->id,
            'clinic_id' => $clinic->id,
            'role_id' => $medicalRole->id,
            'membership_status' => 'active',
        ]);
        $this->assertTrue($target->fresh()->hasRole('recepcionista'));
        $this->assertDatabaseMissing('doctors', [
            'clinic_id' => $clinic->id,
            'user_id' => $target->id,
            'license_number' => 'USR-ROLE-MED',
        ]);
    }

    public function test_changing_medical_user_to_another_role_preserves_professional_status(): void
    {
        $clinic = Clinic::factory()->create();
        $target = $this->userForClinic($clinic, 'medico');
        $doctor = Doctor::factory()->create(['clinic_id' => $clinic->id, 'user_id' => $target->id, 'status' => 'active']);

        $this->actingAs($this->userForClinic($clinic))->put(route('users.update', $target), $this->validUpdatePayload($target, [
            'role' => 'recepcionista',
        ]))->assertRedirect(route('users.show', $target));

        $this->assertDatabaseHas('doctors', ['id' => $doctor->id, 'user_id' => $target->id, 'status' => 'active']);
    }

    public function test_changing_role_in_one_clinic_does_not_modify_doctor_profile_from_another_clinic(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $medicalRole = Role::firstOrCreate(['name' => 'medico', 'guard_name' => 'web']);
        $receptionistRole = Role::firstOrCreate(['name' => 'recepcionista', 'guard_name' => 'web']);
        $administrator = $this->userForClinic($clinicA, 'administrador');
        $target = $this->userForClinic($clinicA, 'medico');
        $target->clinics()->attach($clinicB->id, [
            'role_id' => $medicalRole->id,
            'membership_status' => 'active',
        ]);
        $doctorB = Doctor::factory()->create([
            'clinic_id' => $clinicB->id,
            'user_id' => $target->id,
            'license_number' => 'DOCTOR-CLINIC-B',
            'phone' => '0983333333',
            'consultation_fee' => 75,
            'status' => 'active',
        ]);
        $doctorBUpdatedAt = $doctorB->getRawOriginal('updated_at');

        $this->actingAs($administrator)
            ->put(route('users.update', $target), $this->validUpdatePayload($target, [
                'role' => 'recepcionista',
            ]))
            ->assertRedirect(route('users.show', $target));

        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $target->id,
            'clinic_id' => $clinicA->id,
            'role_id' => $receptionistRole->id,
            'membership_status' => 'active',
        ]);
        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $target->id,
            'clinic_id' => $clinicB->id,
            'role_id' => $medicalRole->id,
            'membership_status' => 'active',
        ]);
        $this->assertSame('active', $doctorB->refresh()->status);
        $this->assertSame('DOCTOR-CLINIC-B', $doctorB->license_number);
        $this->assertSame($doctorBUpdatedAt, $doctorB->getRawOriginal('updated_at'));
    }

    public function test_user_cannot_update_user_from_another_clinic(): void
    {
        [$actor, $target] = $this->userAndOtherClinicUser();
        $this->actingAs($actor)->put(route('users.update', $target), $this->validUpdatePayload($target))->assertForbidden();
    }

    public function test_inactive_membership_can_be_viewed_and_edited_but_not_destroyed(): void
    {
        $clinic = Clinic::factory()->create();
        $receptionist = Role::firstOrCreate(['name' => 'recepcionista', 'guard_name' => 'web']);
        $administrator = $this->userForClinic($clinic, 'administrador');
        $target = User::factory()->create([
            'name' => 'Usuario de Membresia Inactiva',
            'email' => 'membresia.inactiva@mediflow.test',
            'phone' => '0991111111',
            'status' => 'active',
        ]);
        $target->syncRoles(['recepcionista']);
        $target->clinics()->syncWithoutDetaching([
            $clinic->id => ['role_id' => $receptionist->id, 'membership_status' => 'inactive'],
        ]);

        $this->actingAs($administrator)
            ->get(route('users.show', $target))
            ->assertOk();
        $this->get(route('users.edit', $target))
            ->assertOk();
        $this->delete(route('users.destroy', $target))
            ->assertForbidden();

        $this->assertDatabaseHas('users', [
            'id' => $target->id,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $target->id,
            'clinic_id' => $clinic->id,
            'role_id' => $receptionist->id,
            'membership_status' => 'inactive',
        ]);
    }

    public function test_user_cannot_delete_user_from_another_clinic(): void
    {
        [$actor, $target] = $this->userAndOtherClinicUser();
        $this->actingAs($actor)->delete(route('users.destroy', $target))->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $target->id]);
    }

    public function test_user_cannot_delete_self(): void
    {
        $actor = $this->userForClinic(Clinic::factory()->create());
        $this->actingAs($actor)->delete(route('users.destroy', $actor))->assertSessionHasErrors('user');
        $this->assertDatabaseHas('users', ['id' => $actor->id]);
    }

    public function test_last_administrator_of_clinic_cannot_be_deleted(): void
    {
        $clinic = Clinic::factory()->create();
        $administrator = $this->userForClinic($clinic, 'administrador');
        $administratorRole = Role::findByName('administrador', 'web');
        $actor = $this->userForClinic($clinic, 'recepcionista');
        ClinicMembership::where('user_id', $actor->id)->where('clinic_id', $clinic->id)->firstOrFail()->role->givePermissionTo('users.delete');

        $this->actingAs($actor)->delete(route('users.destroy', $administrator))->assertSessionHasErrors('user');
        $this->assertDatabaseHas('users', ['id' => $administrator->id]);
        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $administrator->id,
            'clinic_id' => $clinic->id,
            'role_id' => $administratorRole->id,
            'membership_status' => 'active',
        ]);
    }

    public function test_last_administrator_cannot_change_to_another_role(): void
    {
        $clinic = Clinic::factory()->create();
        $administrator = $this->userForClinic($clinic, 'administrador');
        $administratorRole = Role::findByName('administrador', 'web');
        $actor = $this->userForClinic($clinic, 'recepcionista');
        ClinicMembership::where('user_id', $actor->id)->where('clinic_id', $clinic->id)->firstOrFail()->role->givePermissionTo('users.update');

        $this->actingAs($actor)->put(route('users.update', $administrator), $this->validUpdatePayload($administrator, ['role' => 'medico']))->assertSessionHasErrors('role');
        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $administrator->id,
            'clinic_id' => $clinic->id,
            'role_id' => $administratorRole->id,
            'membership_status' => 'active',
        ]);
    }

    public function test_last_active_administrator_cannot_be_inactivated(): void
    {
        $clinic = Clinic::factory()->create();
        $administrator = $this->userForClinic($clinic, 'administrador', ['status' => 'inactive']);
        $administratorRole = Role::findByName('administrador', 'web');
        $actor = $this->userForClinic($clinic, 'recepcionista');
        ClinicMembership::where('user_id', $actor->id)->where('clinic_id', $clinic->id)->firstOrFail()->role->givePermissionTo('users.update');

        $this->actingAs($actor)
            ->put(route('users.update', $administrator), $this->validUpdatePayload($administrator, ['membership_status' => 'inactive']))
            ->assertSessionHasErrors('membership_status');
        $this->assertSame('inactive', $administrator->refresh()->status);
        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $administrator->id,
            'clinic_id' => $clinic->id,
            'role_id' => $administratorRole->id,
            'membership_status' => 'active',
        ]);
    }

    public function test_valid_membership_administrator_allows_role_change_and_membership_inactivation(): void
    {
        $clinicForRoleChange = Clinic::factory()->create(['status' => 'active']);
        $targetForRoleChange = $this->userForClinic($clinicForRoleChange, 'administrador', ['status' => 'active']);
        $replacementWithoutGlobalRole = $this->userForClinic($clinicForRoleChange, 'administrador', ['status' => 'active']);
        $replacementWithoutGlobalRole->syncRoles('medico');
        $actorForRoleChange = $this->clinicManagerWithPermission($clinicForRoleChange, 'users.update');

        $this->actingAs($actorForRoleChange)
            ->put(route('users.update', $targetForRoleChange), $this->validUpdatePayload($targetForRoleChange, [
                'role' => 'medico',
            ]))
            ->assertRedirect(route('users.show', $targetForRoleChange));

        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $targetForRoleChange->id,
            'clinic_id' => $clinicForRoleChange->id,
            'role_id' => Role::findByName('medico', 'web')->id,
            'membership_status' => 'active',
        ]);

        $clinicForInactivation = Clinic::factory()->create(['status' => 'active']);
        $targetForInactivation = $this->userForClinic($clinicForInactivation, 'administrador', ['status' => 'active']);
        $replacementSuperAdmin = $this->userForClinic($clinicForInactivation, 'administrador', ['status' => 'active']);
        $replacementSuperAdmin->syncRoles(Role::findOrCreate('super_admin', 'web'));
        $actorForInactivation = $this->clinicManagerWithPermission($clinicForInactivation, 'users.update');

        $this->actingAs($actorForInactivation)
            ->put(route('users.update', $targetForInactivation), $this->validUpdatePayload($targetForInactivation, [
                'membership_status' => 'inactive',
            ]))
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $targetForInactivation->id,
            'clinic_id' => $clinicForInactivation->id,
            'membership_status' => 'inactive',
        ]);
        $this->assertSame('active', $targetForInactivation->refresh()->status);
    }

    public function test_invalid_administrator_replacements_cannot_authorize_update_removal(): void
    {
        foreach ($this->invalidAdministratorReplacementVariants() as $variant) {
            $clinic = Clinic::factory()->create(['status' => 'active']);
            $target = $this->userForClinic($clinic, 'administrador', ['status' => 'active']);
            $actor = $this->clinicManagerWithPermission($clinic, 'users.update');
            $this->invalidAdministratorReplacement($variant, $clinic);

            $this->actingAs($actor)
                ->put(route('users.update', $target), $this->validUpdatePayload($target, [
                    'role' => 'medico',
                    'membership_status' => 'inactive',
                ]))
                ->assertSessionHasErrors(['role', 'membership_status']);

            $this->assertDatabaseHas('clinic_user', [
                'user_id' => $target->id,
                'clinic_id' => $clinic->id,
                'role_id' => Role::findByName('administrador', 'web')->id,
                'membership_status' => 'active',
            ]);
        }
    }

    public function test_target_global_role_does_not_override_administrator_membership_on_update(): void
    {
        $clinic = Clinic::factory()->create(['status' => 'active']);
        $target = $this->userForClinic($clinic, 'administrador', ['status' => 'active']);
        $target->syncRoles('medico');
        $actor = $this->clinicManagerWithPermission($clinic, 'users.update');

        $this->actingAs($actor)
            ->put(route('users.update', $target), $this->validUpdatePayload($target, ['role' => 'medico']))
            ->assertSessionHasErrors('role');

        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $target->id,
            'clinic_id' => $clinic->id,
            'role_id' => Role::findByName('administrador', 'web')->id,
            'membership_status' => 'active',
        ]);
    }

    public function test_invalid_administrator_replacements_cannot_authorize_destroy(): void
    {
        foreach ($this->invalidAdministratorReplacementVariants() as $variant) {
            $clinic = Clinic::factory()->create(['status' => 'active']);
            $target = $this->userForClinic($clinic, 'administrador', ['status' => 'active']);
            $actor = $this->clinicManagerWithPermission($clinic, 'users.delete');
            $this->invalidAdministratorReplacement($variant, $clinic);

            $this->actingAs($actor)
                ->delete(route('users.destroy', $target))
                ->assertSessionHasErrors('user');

            $this->assertDatabaseHas('users', ['id' => $target->id]);
            $this->assertDatabaseHas('clinic_user', [
                'user_id' => $target->id,
                'clinic_id' => $clinic->id,
                'membership_status' => 'active',
            ]);
        }
    }

    public function test_valid_replacement_allows_complete_administrator_deletion(): void
    {
        $clinic = Clinic::factory()->create(['status' => 'active']);
        $target = $this->userForClinic($clinic, 'administrador', ['status' => 'active']);
        $replacement = $this->userForClinic($clinic, 'administrador', ['status' => 'active']);
        $replacement->syncRoles('medico');
        $actor = $this->clinicManagerWithPermission($clinic, 'users.delete');

        $this->actingAs($actor)
            ->delete(route('users.destroy', $target))
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseMissing('users', ['id' => $target->id]);
        $this->assertDatabaseHas('users', ['id' => $replacement->id, 'status' => 'active']);
    }

    public function test_shared_administrator_deactivation_preserves_identity_and_other_memberships(): void
    {
        $clinicA = Clinic::factory()->create(['status' => 'active']);
        $clinicB = Clinic::factory()->create(['status' => 'active']);
        $target = $this->userForClinic($clinicA, 'administrador', ['status' => 'active']);
        $medicoRole = Role::findByName('medico', 'web');
        $target->clinics()->syncWithoutDetaching([
            $clinicB->id => [
                'role_id' => $medicoRole->id,
                'membership_status' => 'active',
            ],
        ]);
        $this->userForClinic($clinicA, 'administrador', ['status' => 'active']);
        $actor = $this->clinicManagerWithPermission($clinicA, 'users.delete');

        $this->actingAs($actor)
            ->delete(route('users.destroy', $target))
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseHas('users', ['id' => $target->id, 'status' => 'active']);
        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $target->id,
            'clinic_id' => $clinicA->id,
            'membership_status' => 'inactive',
        ]);
        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $target->id,
            'clinic_id' => $clinicB->id,
            'role_id' => $medicoRole->id,
            'membership_status' => 'active',
        ]);
    }

    public function test_signed_prescription_still_blocks_complete_administrator_deletion(): void
    {
        $clinic = Clinic::factory()->create(['status' => 'active']);
        $target = $this->userForClinic($clinic, 'administrador', ['status' => 'active']);
        $this->userForClinic($clinic, 'administrador', ['status' => 'active']);
        $actor = $this->clinicManagerWithPermission($clinic, 'users.delete');
        Prescription::factory()->create(['signed_by_user_id' => $target->id]);

        $this->actingAs($actor)
            ->deleteJson(route('users.destroy', $target))
            ->assertStatus(409)
            ->assertJsonPath('code', 'USER_REQUIRES_DEACTIVATION');

        $this->assertDatabaseHas('users', ['id' => $target->id]);
    }

    public function test_super_admin_with_administrator_membership_has_no_destroy_bypass(): void
    {
        $clinic = Clinic::factory()->create(['status' => 'active']);
        $target = $this->userForClinic($clinic, 'administrador', ['status' => 'active']);
        $target->syncRoles(Role::findOrCreate('super_admin', 'web'));
        $actor = $this->clinicManagerWithPermission($clinic, 'users.delete');

        $this->actingAs($actor)
            ->delete(route('users.destroy', $target))
            ->assertSessionHasErrors('user');

        $this->assertDatabaseHas('users', ['id' => $target->id]);
    }

    public function test_primary_administrator_cannot_be_deleted(): void
    {
        $clinic = Clinic::factory()->create();
        $primary = $this->userForClinic($clinic, 'administrador', ['email' => 'administracion-protegida@example.test']);
        $this->userForClinic($clinic, 'administrador');
        $actor = $this->userForClinic($clinic, 'recepcionista');
        ClinicMembership::where('user_id', $actor->id)->where('clinic_id', $clinic->id)->firstOrFail()->role->givePermissionTo('users.delete');

        $this->actingAs($actor)->delete(route('users.destroy', $primary))->assertSessionHasErrors('user');
        $this->assertDatabaseHas('users', ['id' => $primary->id]);
    }

    public function test_required_name_is_validated(): void
    {
        $this->actingAs($this->userForClinic(Clinic::factory()->create()))->post(route('users.store'), $this->validPayload(['name' => '']))->assertSessionHasErrors('name');
    }

    public function test_email_must_be_unique(): void
    {
        $clinic = Clinic::factory()->create();
        $existing = $this->userForClinic($clinic);
        $this->actingAs($this->userForClinic($clinic))->post(route('users.store'), $this->validPayload(['email' => $existing->email]))->assertSessionHasErrors('email');
    }

    public function test_users_store_rejects_administrator_password_fields(): void
    {
        $email = 'password-prohibited@mediflow.test';

        $this->actingAs($this->userForClinic(Clinic::factory()->create()))
            ->post(route('users.store'), [
                ...$this->validPayload(['email' => $email]),
                'password' => 'Password 12345',
                'password_confirmation' => 'Password 12345',
            ])->assertSessionHasErrors(['password', 'password_confirmation']);

        $this->assertDatabaseMissing('user_invitations', ['email' => $email]);
        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    public function test_role_must_be_valid(): void
    {
        $this->actingAs($this->userForClinic(Clinic::factory()->create()))->post(route('users.store'), $this->validPayload(['role' => 'superadmin']))->assertSessionHasErrors('role');
    }

    public function test_search_by_name_works(): void
    {
        $clinic = Clinic::factory()->create();
        $matching = $this->userForClinic($clinic, overrides: ['name' => 'Nombre Encontrable']);
        $other = $this->userForClinic($clinic, overrides: ['name' => 'Nombre Oculto']);
        $this->actingAs($this->userForClinic($clinic))->get(route('users.index', ['search' => 'Encontrable']))->assertSee($matching->name)->assertDontSee($other->name);
    }

    public function test_search_by_email_works(): void
    {
        $clinic = Clinic::factory()->create();
        $matching = $this->userForClinic($clinic, overrides: ['email' => 'buscar.usuario@mediflow.test']);
        $other = $this->userForClinic($clinic, overrides: ['email' => 'oculto.usuario@mediflow.test']);
        $this->actingAs($this->userForClinic($clinic))->get(route('users.index', ['search' => 'buscar.usuario']))->assertSee($matching->email)->assertDontSee($other->email);
    }

    public function test_filter_by_role_works(): void
    {
        $clinic = Clinic::factory()->create();
        $doctor = $this->userForClinic($clinic, 'medico');
        $receptionist = $this->userForClinic($clinic, 'recepcionista');
        $doctorRole = Role::findByName('medico', 'web');
        $receptionistRole = Role::findByName('recepcionista', 'web');

        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'role_id' => $doctorRole->id,
            'membership_status' => 'active',
        ]);
        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $receptionist->id,
            'clinic_id' => $clinic->id,
            'role_id' => $receptionistRole->id,
            'membership_status' => 'active',
        ]);

        $this->actingAs($this->userForClinic($clinic))->get(route('users.index', ['role' => 'medico']))
            ->assertViewHas('users', fn ($users) => $users->contains('id', $doctor->id) && ! $users->contains('id', $receptionist->id));
    }

    public function test_filter_by_status_works(): void
    {
        $clinic = Clinic::factory()->create();
        $active = $this->userForClinic($clinic, overrides: ['status' => 'active']);
        $inactive = $this->userForClinic($clinic, overrides: ['status' => 'active']);
        $inactive->clinics()->updateExistingPivot($clinic->id, ['membership_status' => 'inactive']);

        $this->actingAs($this->userForClinic($clinic))->get(route('users.index', ['status' => 'inactive']))
            ->assertViewHas('users', fn ($users) => $users->contains('id', $inactive->id) && ! $users->contains('id', $active->id));
    }

    public function test_inactive_membership_is_rendered_with_status_badge(): void
    {
        $clinic = Clinic::factory()->create();
        $inactive = $this->userForClinic($clinic, overrides: ['name' => 'Usuario Inactivo Badge', 'status' => 'active']);
        $inactive->clinics()->updateExistingPivot($clinic->id, ['membership_status' => 'inactive']);

        $this->actingAs($this->userForClinic($clinic))
            ->get(route('users.index'))
            ->assertOk()
            ->assertSee($inactive->name)
            ->assertSee('Inactivo');
    }

    public function test_sidebar_links_to_users_module(): void
    {
        $user = $this->userForClinic(Clinic::factory()->create());
        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('Usuarios y Roles')->assertSee(route('users.index'), escape: false);
    }

    public function test_non_protected_user_can_be_deleted(): void
    {
        $clinic = Clinic::factory()->create();
        $actor = $this->userForClinic($clinic, 'administrador');
        $target = $this->userForClinic($clinic, 'recepcionista');
        $this->actingAs($actor)->delete(route('users.destroy', $target))->assertRedirect(route('users.index'))->assertSessionHas('success');
        $this->assertDatabaseMissing('users', ['id' => $target->id]);
    }

    public function test_deleting_shared_user_from_one_clinic_preserves_identity_and_other_clinic_membership(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $administrator = $this->userForClinic($clinicA, 'administrador');
        $administrator->clinics()->sync([$clinicA->id]);

        $target = $this->userForClinic($clinicA, 'recepcionista');
        $target->clinics()->sync([$clinicA->id, $clinicB->id]);

        $this->actingAs($administrator)
            ->delete(route('users.destroy', $target))
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseHas('users', ['id' => $target->id]);
        $this->assertDatabaseHas('clinic_user', ['user_id' => $target->id, 'clinic_id' => $clinicB->id]);
    }

    public function test_last_administrator_cannot_delete_account_from_profile(): void
    {
        $administrator = $this->userForClinic(Clinic::factory()->create(), 'administrador');

        $this->actingAs($administrator)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrorsIn('userDeletion', 'password');

        $this->assertDatabaseHas('users', ['id' => $administrator->id]);
    }

    public function test_actor_cannot_create_user_in_clinic_without_membership_users_create_permission(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $actor = $this->userForClinic($clinicA, 'administrador');
        $limitedRole = $this->roleWithPermissions('cross_clinic_limited_creator', ['users.view']);
        $this->attachMembership($actor, $clinicB, $limitedRole);
        $email = 'cross-clinic-create-denied@mediflow.test';
        $doctorCount = Doctor::count();
        $clinicBMembershipCount = ClinicMembership::query()
            ->where('clinic_id', $clinicB->id)
            ->count();

        $this->actingAs($actor)->from(route('users.create'))
            ->post(route('users.store'), $this->validPayload([
                'email' => $email,
                'role' => 'administrador',
                'clinic_ids' => [$clinicA->id, $clinicB->id],
            ]))->assertRedirect(route('users.create'))->assertSessionHasErrors('clinic_ids');

        $this->assertDatabaseMissing('users', ['email' => $email]);
        $this->assertSame($clinicBMembershipCount, ClinicMembership::query()
            ->where('clinic_id', $clinicB->id)
            ->count());
        $this->assertSame($doctorCount, Doctor::count());
    }

    public function test_actor_cannot_add_user_membership_in_clinic_without_membership_users_create_permission(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $actor = $this->userForClinic($clinicA, 'administrador');
        $limitedRole = $this->roleWithPermissions('cross_clinic_limited_updater', ['users.view']);
        $this->attachMembership($actor, $clinicB, $limitedRole);
        $target = $this->userForClinic($clinicA, 'recepcionista', [
            'name' => 'Identidad original',
            'email' => 'cross-clinic-update-denied@mediflow.test',
        ]);
        $membershipA = ClinicMembership::query()->where('user_id', $target->id)
            ->where('clinic_id', $clinicA->id)->firstOrFail();

        $this->actingAs($actor)->from(route('users.edit', $target))
            ->put(route('users.update', $target), $this->validUpdatePayload($target, [
                'clinic_ids' => [$clinicA->id, $clinicB->id],
            ]))->assertRedirect(route('users.edit', $target))->assertSessionHasErrors('clinic_ids');

        $target->refresh();
        $this->assertSame('Identidad original', $target->name);
        $this->assertSame('cross-clinic-update-denied@mediflow.test', $target->email);
        $this->assertDatabaseMissing('clinic_user', ['user_id' => $target->id, 'clinic_id' => $clinicB->id]);
        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $target->id,
            'clinic_id' => $clinicA->id,
            'role_id' => $membershipA->role_id,
            'membership_status' => 'active',
        ]);
        $this->assertDatabaseMissing('doctors', ['user_id' => $target->id, 'clinic_id' => $clinicB->id]);
    }

    public function test_actor_can_invite_user_to_each_clinic_where_membership_role_has_users_create_permission(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $actor = $this->userForClinic($clinicA, 'administrador');
        $creatorRole = $this->roleWithPermissions('cross_clinic_creator', ['users.create']);
        $this->attachMembership($actor, $clinicB, $creatorRole);
        $email = 'cross-clinic-create-allowed@mediflow.test';
        $requestedRole = Role::findOrCreate('recepcionista', 'web');

        $this->actingAs($actor)->post(route('users.store'), $this->validPayload([
            'email' => $email,
            'role' => 'recepcionista',
            'clinic_ids' => [$clinicB->id],
        ]))->assertRedirect(route('users.index'))->assertSessionHas('success');

        $invitation = UserInvitation::query()->where('email', $email)->firstOrFail();
        $this->assertSame($clinicA->id, $invitation->clinic_id);
        $this->assertSame($requestedRole->id, $invitation->role_id);
        foreach ([$clinicA->id, $clinicB->id] as $clinicId) {
            $this->assertDatabaseHas('user_invitation_clinics', [
                'user_invitation_id' => $invitation->id,
                'clinic_id' => $clinicId,
                'role_id' => $requestedRole->id,
            ]);
        }
        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    public function test_actor_can_add_new_membership_when_current_clinic_allows_update_and_destination_allows_create(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $updaterRole = $this->roleWithPermissions('cross_clinic_current_updater', ['users.update']);
        $creatorRole = $this->roleWithPermissions('cross_clinic_destination_creator', ['users.create']);
        $actor = $this->userForClinic($clinicA, $updaterRole->name);
        $this->attachMembership($actor, $clinicB, $creatorRole);
        $target = $this->userForClinic($clinicA, 'recepcionista');
        $membershipA = ClinicMembership::query()->where('user_id', $target->id)
            ->where('clinic_id', $clinicA->id)->firstOrFail();

        $this->actingAs($actor)->put(route('users.update', $target), $this->validUpdatePayload($target, [
            'clinic_ids' => [$clinicA->id, $clinicB->id],
        ]))->assertRedirect(route('users.show', $target))->assertSessionHas('success');

        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $target->id,
            'clinic_id' => $clinicA->id,
            'role_id' => $membershipA->role_id,
            'membership_status' => $membershipA->membership_status,
        ]);
        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $target->id,
            'clinic_id' => $clinicB->id,
            'role_id' => $membershipA->role_id,
            'membership_status' => 'active',
        ]);
    }

    public function test_global_role_direct_permission_and_super_admin_do_not_authorize_destination_clinic_assignments(): void
    {
        foreach (['global_role', 'direct_permission', 'super_admin'] as $variant) {
            $clinicA = Clinic::factory()->create();
            $clinicB = Clinic::factory()->create();
            $creatorRole = $this->roleWithPermissions('cross_clinic_creator_'.$variant, ['users.create']);
            $limitedRole = $this->roleWithPermissions('cross_clinic_limited_'.$variant, ['users.view']);
            $actor = $this->userForClinic($clinicA, $creatorRole->name);
            $this->attachMembership($actor, $clinicB, $limitedRole);

            if ($variant === 'global_role') {
                $actor->syncRoles(['administrador']);
            } elseif ($variant === 'direct_permission') {
                $actor->givePermissionTo(Permission::findOrCreate('users.create', 'web'));
            } else {
                $actor->syncRoles([Role::findOrCreate('super_admin', 'web')]);
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $email = "cross-clinic-{$variant}@mediflow.test";

            $this->actingAs($actor)->from(route('users.create'))
                ->post(route('users.store'), $this->validPayload([
                    'email' => $email,
                    'clinic_ids' => [$clinicA->id, $clinicB->id],
                ]))->assertRedirect(route('users.create'))->assertSessionHasErrors('clinic_ids');

            $this->assertDatabaseMissing('users', ['email' => $email]);
        }
    }

    public function test_user_assignment_forms_show_only_active_web_memberships_with_users_create_permission(): void
    {
        $clinicA = Clinic::factory()->create(['name' => 'Clínica Administrable']);
        $clinicB = Clinic::factory()->create(['name' => 'Clínica Sin Permiso']);
        $inactiveClinic = Clinic::factory()->create(['name' => 'Clínica Inactiva', 'status' => 'inactive']);
        $pendingClinic = Clinic::factory()->create(['name' => 'Clínica Pendiente']);
        $inactiveMembershipClinic = Clinic::factory()->create(['name' => 'Clínica Membresía Inactiva']);
        $noRoleClinic = Clinic::factory()->create(['name' => 'Clínica Sin Rol']);
        $apiRoleClinic = Clinic::factory()->create(['name' => 'Clínica Rol API']);
        $actor = $this->userForClinic($clinicA, 'administrador');
        $creatorRole = $this->roleWithPermissions('cross_clinic_form_creator', ['users.create']);
        $limitedRole = $this->roleWithPermissions('cross_clinic_form_limited', ['users.view']);
        $target = $this->userForClinic($clinicA, 'recepcionista');

        $this->attachMembership($actor, $clinicB, $limitedRole);
        $this->attachMembership($actor, $inactiveClinic, $creatorRole);
        $this->attachMembership($actor, $pendingClinic, $creatorRole, 'pending');
        $this->attachMembership($actor, $inactiveMembershipClinic, $creatorRole, 'inactive');
        $this->attachMembership($actor, $noRoleClinic, null);
        $this->attachMembership($actor, $apiRoleClinic, Role::findOrCreate('cross_clinic_form_api', 'api'));

        foreach ([route('users.create'), route('users.edit', $target)] as $url) {
            $this->actingAs($actor)->get($url)->assertOk()
                ->assertSee('Clínica Administrable')
                ->assertDontSee('name="clinic_ids[]" value="'.$clinicB->id.'"', false)
                ->assertDontSee('name="clinic_ids[]" value="'.$inactiveClinic->id.'"', false)
                ->assertDontSee('name="clinic_ids[]" value="'.$pendingClinic->id.'"', false)
                ->assertDontSee('name="clinic_ids[]" value="'.$inactiveMembershipClinic->id.'"', false)
                ->assertDontSee('name="clinic_ids[]" value="'.$noRoleClinic->id.'"', false)
                ->assertDontSee('name="clinic_ids[]" value="'.$apiRoleClinic->id.'"', false);
        }

        $this->attachMembership($actor, $clinicB, $creatorRole);

        $this->actingAs($actor)->get(route('users.create'))->assertOk()
            ->assertSee('Clínica Administrable')
            ->assertDontSee('name="clinic_ids[]" value="'.$clinicA->id.'"', false)
            ->assertSee('name="clinic_ids[]" value="'.$clinicB->id.'"', false);
    }

    public function test_actor_with_users_update_can_update_existing_current_membership_without_users_create(): void
    {
        $clinic = Clinic::factory()->create();
        $updaterRole = $this->roleWithPermissions('cross_clinic_local_updater', ['users.update']);
        $actor = $this->userForClinic($clinic, $updaterRole->name);
        $target = $this->userForClinic($clinic, 'recepcionista');

        $this->actingAs($actor)->put(route('users.update', $target), $this->validUpdatePayload($target, [
            'role' => 'caja_finanzas',
            'membership_status' => 'active',
        ]))->assertRedirect(route('users.show', $target))->assertSessionHas('success');

        $this->assertDatabaseHas('clinic_user', [
            'user_id' => $target->id,
            'clinic_id' => $clinic->id,
            'role_id' => Role::findOrCreate('caja_finanzas', 'web')->id,
            'membership_status' => 'active',
        ]);
    }

    public function test_manageable_clinics_fail_closed_for_inactive_actor_even_when_controller_is_invoked_directly(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $creatorRole = $this->roleWithPermissions(
            'cross_clinic_inactive_actor_creator',
            ['users.create'],
        );
        $actor = $this->userForClinic($clinicA, $creatorRole->name);
        $this->attachMembership($actor, $clinicB, $creatorRole);
        $target = $this->userForClinic($clinicA, 'recepcionista');

        $actor->forceFill([
            'status' => 'inactive',
        ])->save();

        $this->actingAs($actor);
        $controller = app(UserController::class);

        $createView = $controller->create();
        $createClinics = $createView->getData()['availableClinics'];
        $this->assertCount(0, $createClinics);

        $editView = $controller->edit($target);
        $editClinics = $editView->getData()['availableClinics'];
        $this->assertCount(0, $editClinics);
    }

    private function roleWithPermissions(string $name, array $permissions): Role
    {
        $role = Role::findOrCreate($name, 'web');
        $role->syncPermissions(array_map(
            fn (string $permission): Permission => Permission::findOrCreate($permission, 'web'),
            $permissions,
        ));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $role;
    }

    private function attachMembership(User $user, Clinic $clinic, ?Role $role, string $status = 'active'): void
    {
        $membership = ClinicMembership::query()
            ->where('user_id', $user->id)
            ->where('clinic_id', $clinic->id)
            ->first();

        if ($membership) {
            $membership->update([
                'role_id' => $role?->id,
                'membership_status' => $status,
            ]);

            return;
        }

        $user->clinics()->attach($clinic->id, [
            'role_id' => $role?->id,
            'membership_status' => $status,
        ]);
    }

    private function clinicManagerWithPermission(Clinic $clinic, string $permissionName): User
    {
        $actor = $this->userForClinic($clinic, 'recepcionista', ['status' => 'active']);
        $permission = Permission::findOrCreate($permissionName, 'web');
        $membership = ClinicMembership::query()
            ->with('role')
            ->where('user_id', $actor->id)
            ->where('clinic_id', $clinic->id)
            ->firstOrFail();
        $membership->role->givePermissionTo($permission);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $actor;
    }

    /** @return list<string> */
    private function invalidAdministratorReplacementVariants(): array
    {
        return [
            'inactive_user',
            'pending_membership',
            'inactive_membership',
            'api_guard',
            'global_administrator_medico_membership',
            'direct_permission_medico_membership',
            'super_admin_medico_membership',
            'other_clinic',
        ];
    }

    private function invalidAdministratorReplacement(string $variant, Clinic $clinic): User
    {
        if ($variant === 'inactive_user') {
            return $this->userForClinic($clinic, 'administrador', ['status' => 'inactive']);
        }

        if ($variant === 'other_clinic') {
            return $this->userForClinic(
                Clinic::factory()->create(['status' => 'active']),
                'administrador',
                ['status' => 'active'],
            );
        }

        $membershipRole = in_array($variant, [
            'global_administrator_medico_membership',
            'direct_permission_medico_membership',
            'super_admin_medico_membership',
            'api_guard',
        ], true) ? 'medico' : 'administrador';
        $replacement = $this->userForClinic($clinic, $membershipRole, ['status' => 'active']);
        $membership = ClinicMembership::query()
            ->where('user_id', $replacement->id)
            ->where('clinic_id', $clinic->id)
            ->firstOrFail();

        if ($variant === 'pending_membership') {
            $membership->update(['membership_status' => 'pending']);
        } elseif ($variant === 'inactive_membership') {
            $membership->update(['membership_status' => 'inactive']);
        } elseif ($variant === 'api_guard') {
            $membership->update(['role_id' => Role::findOrCreate('administrador', 'api')->id]);
        } elseif ($variant === 'global_administrator_medico_membership') {
            $replacement->syncRoles('administrador');
        } elseif ($variant === 'direct_permission_medico_membership') {
            $replacement->givePermissionTo([
                Permission::findOrCreate('users.update', 'web'),
                Permission::findOrCreate('users.delete', 'web'),
            ]);
        } elseif ($variant === 'super_admin_medico_membership') {
            $replacement->syncRoles(Role::findOrCreate('super_admin', 'web'));
        }

        return $replacement;
    }

    private function userForClinic(Clinic $clinic, string $role = 'administrador', array $overrides = []): User
    {
        $membershipRole = Role::firstOrCreate([
            'name' => $role,
            'guard_name' => 'web',
        ]);

        $user = User::factory()->create([
            'clinic_id' => $clinic->id,
            'current_clinic_id' => $clinic->id,
            'status' => 'active',
            ...$overrides,
        ]);
        $user->syncRoles([$role]);

        $membership = ClinicMembership::query()
            ->where('user_id', $user->id)
            ->where('clinic_id', $clinic->id)
            ->first();

        if ($membership) {
            $membership->update([
                'role_id' => $membershipRole->id,
                'membership_status' => 'active',
            ]);
        } else {
            $user->clinics()->attach($clinic->id, [
                'role_id' => $membershipRole->id,
                'membership_status' => 'active',
            ]);
        }

        return $user;
    }

    /** @return array{0: User, 1: User} */
    private function userAndOtherClinicUser(): array
    {
        return [
            $this->userForClinic(Clinic::factory()->create()),
            $this->userForClinic(Clinic::factory()->create()),
        ];
    }

    /** @param array<string, mixed> $overrides */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Usuario Nuevo',
            'email' => fake()->unique()->safeEmail(),
            'phone' => '0991234567',
            'role' => 'recepcionista',
            'specialty_id' => null,
            'license_number' => null,
            'doctor_phone' => null,
            'consultation_fee' => '0.00',
            'doctor_status' => 'active',
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides */
    private function validUpdatePayload(User $user, array $overrides = []): array
    {
        $clinicId = (int) (auth()->user()?->activeClinicId() ?? $user->current_clinic_id ?? $user->clinic_id);
        $membership = ClinicMembership::query()
            ->with('role')
            ->where('user_id', $user->id)
            ->where('clinic_id', $clinicId)
            ->first();
        $doctor = Doctor::query()
            ->where('user_id', $user->id)
            ->where('clinic_id', $clinicId)
            ->first();

        return array_merge([
            'role' => $membership?->role?->name ?? 'recepcionista',
            'membership_status' => $membership?->membership_status ?? 'active',
            'specialty_id' => $doctor?->specialty_id,
            'license_number' => $doctor?->license_number,
            'doctor_phone' => $doctor?->phone,
            'consultation_fee' => $doctor?->consultation_fee ?? '0.00',
            'doctor_status' => $doctor?->status ?? 'active',
        ], $overrides);
    }
}
