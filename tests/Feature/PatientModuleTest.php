<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Support\RolePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PatientModuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_patients_index(): void
    {
        $this->get(route('patients.index'))
            ->assertRedirect(route('login', absolute: false));
    }

    public function test_authenticated_user_can_see_patients_from_own_clinic(): void
    {
        $clinic = Clinic::factory()->create();
        $otherClinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic);
        $ownPatient = Patient::factory()->for($clinic)->create(['first_name' => 'Ana', 'last_name' => 'Lopez']);
        $otherPatient = Patient::factory()->for($otherClinic)->create(['first_name' => 'Carlos', 'last_name' => 'Mendoza']);

        $this->actingAs($user)
            ->get(route('patients.index'))
            ->assertOk()
            ->assertSee($ownPatient->full_name)
            ->assertDontSee($otherPatient->full_name);
    }

    public function test_authenticated_user_can_open_create_patient_form(): void
    {
        $user = $this->userForClinic(Clinic::factory()->create());

        $this->actingAs($user)
            ->get(route('patients.create'))
            ->assertOk()
            ->assertSee('Nuevo paciente');
    }

    public function test_authenticated_user_can_create_valid_patient(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic);

        $response = $this->actingAs($user)
            ->post(route('patients.store'), $this->validPatientPayload([
                'first_name' => 'Maria',
                'last_name' => 'Alvarez',
                'identification_number' => 'PAT-1001',
            ]));

        $response
            ->assertRedirect(route('patients.index'))
            ->assertSessionHas('success', 'Paciente creado correctamente.');

        $this->assertDatabaseHas('patients', [
            'clinic_id' => $clinic->id,
            'first_name' => 'Maria',
            'last_name' => 'Alvarez',
            'identification_number' => 'PAT-1001',
        ]);
    }

    public function test_patient_cannot_be_created_without_first_name(): void
    {
        $user = $this->userForClinic(Clinic::factory()->create());

        $this->actingAs($user)
            ->from(route('patients.create'))
            ->post(route('patients.store'), $this->validPatientPayload(['first_name' => '']))
            ->assertRedirect(route('patients.create'))
            ->assertSessionHasErrors('first_name');
    }

    public function test_patient_cannot_be_created_without_last_name(): void
    {
        $user = $this->userForClinic(Clinic::factory()->create());

        $this->actingAs($user)
            ->from(route('patients.create'))
            ->post(route('patients.store'), $this->validPatientPayload(['last_name' => '']))
            ->assertRedirect(route('patients.create'))
            ->assertSessionHasErrors('last_name');
    }

    public function test_patient_identification_number_must_be_unique(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic);
        Patient::factory()->for($clinic)->create(['identification_number' => 'DUP-100']);

        $this->actingAs($user)
            ->from(route('patients.create'))
            ->post(route('patients.store'), $this->validPatientPayload(['identification_number' => 'DUP-100']))
            ->assertRedirect(route('patients.create'))
            ->assertSessionHasErrors('identification_number');
    }

    public function test_authenticated_user_can_view_patient_from_own_clinic(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic);
        $patient = Patient::factory()->for($clinic)->create();

        $this->actingAs($user)
            ->get(route('patients.show', $patient))
            ->assertOk()
            ->assertSee($patient->full_name);
    }

    public function test_authenticated_user_can_open_edit_form_for_own_patient(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic);
        $patient = Patient::factory()->for($clinic)->create();

        $this->actingAs($user)
            ->get(route('patients.edit', $patient))
            ->assertOk()
            ->assertSee('Editar paciente')
            ->assertSee($patient->full_name);
    }

    public function test_authenticated_user_can_update_patient_from_own_clinic(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic);
        $patient = Patient::factory()->for($clinic)->create(['identification_number' => 'UPD-100']);

        $response = $this->actingAs($user)
            ->put(route('patients.update', $patient), $this->validPatientPayload([
                'first_name' => 'Updated',
                'last_name' => 'Patient',
                'identification_number' => 'UPD-100',
                'status' => 'inactive',
            ]));

        $response
            ->assertRedirect(route('patients.show', $patient))
            ->assertSessionHas('success', 'Paciente actualizado correctamente.');

        $this->assertDatabaseHas('patients', [
            'id' => $patient->id,
            'clinic_id' => $clinic->id,
            'first_name' => 'Updated',
            'last_name' => 'Patient',
            'status' => 'inactive',
        ]);
    }

    public function test_authenticated_user_can_delete_patient_from_own_clinic(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic);
        $patient = Patient::factory()->for($clinic)->create();

        $this->actingAs($user)
            ->delete(route('patients.destroy', $patient))
            ->assertRedirect(route('patients.index'))
            ->assertSessionHas('success', 'Paciente eliminado correctamente.');

        $this->assertDatabaseMissing('patients', [
            'id' => $patient->id,
        ]);
    }

    public function test_search_by_patient_name_works(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic);
        $matchingPatient = Patient::factory()->for($clinic)->create(['first_name' => 'Isabella', 'last_name' => 'Vera']);
        $otherPatient = Patient::factory()->for($clinic)->create(['first_name' => 'Roberto', 'last_name' => 'Salas']);

        $this->actingAs($user)
            ->get(route('patients.index', ['search' => 'Isabella']))
            ->assertOk()
            ->assertSee($matchingPatient->full_name)
            ->assertDontSee($otherPatient->full_name);
    }

    public function test_search_by_identification_number_works(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic);
        $matchingPatient = Patient::factory()->for($clinic)->create(['identification_number' => 'ID-SEARCH-1']);
        $otherPatient = Patient::factory()->for($clinic)->create(['identification_number' => 'ID-SEARCH-2']);

        $this->actingAs($user)
            ->get(route('patients.index', ['search' => 'ID-SEARCH-1']))
            ->assertOk()
            ->assertSee($matchingPatient->identification_number)
            ->assertDontSee($otherPatient->identification_number);
    }

    public function test_filter_by_active_status_works(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic);
        $activePatient = Patient::factory()->for($clinic)->create([
            'first_name' => 'Activo',
            'last_name' => 'Visible',
            'status' => 'active',
        ]);
        $inactivePatient = Patient::factory()->for($clinic)->create([
            'first_name' => 'Inactivo',
            'last_name' => 'Oculto',
            'status' => 'inactive',
        ]);

        $this->actingAs($user)
            ->get(route('patients.index', ['status' => 'active']))
            ->assertOk()
            ->assertSee($activePatient->full_name)
            ->assertDontSee($inactivePatient->full_name);
    }

    public function test_filter_by_inactive_status_works(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic);
        $activePatient = Patient::factory()->for($clinic)->create([
            'first_name' => 'Activo',
            'last_name' => 'Oculto',
            'status' => 'active',
        ]);
        $inactivePatient = Patient::factory()->for($clinic)->create([
            'first_name' => 'Inactivo',
            'last_name' => 'Visible',
            'status' => 'inactive',
        ]);

        $this->actingAs($user)
            ->get(route('patients.index', ['status' => 'inactive']))
            ->assertOk()
            ->assertSee($inactivePatient->full_name)
            ->assertDontSee($activePatient->full_name);
    }

    public function test_user_cannot_view_patient_from_another_clinic(): void
    {
        [$user, $otherPatient] = $this->userAndOtherClinicPatient();

        $this->actingAs($user)
            ->get(route('patients.show', $otherPatient))
            ->assertForbidden();
    }

    public function test_user_cannot_edit_patient_from_another_clinic(): void
    {
        [$user, $otherPatient] = $this->userAndOtherClinicPatient();

        $this->actingAs($user)
            ->get(route('patients.edit', $otherPatient))
            ->assertForbidden();
    }

    public function test_user_cannot_update_patient_from_another_clinic(): void
    {
        [$user, $otherPatient] = $this->userAndOtherClinicPatient();

        $this->actingAs($user)
            ->put(route('patients.update', $otherPatient), $this->validPatientPayload([
                'identification_number' => $otherPatient->identification_number,
            ]))
            ->assertForbidden();
    }

    public function test_user_cannot_delete_patient_from_another_clinic(): void
    {
        [$user, $otherPatient] = $this->userAndOtherClinicPatient();

        $this->actingAs($user)
            ->delete(route('patients.destroy', $otherPatient))
            ->assertForbidden();

        $this->assertDatabaseHas('patients', [
            'id' => $otherPatient->id,
        ]);
    }

    public function test_patient_blood_type_accepts_allowed_values(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic);

        foreach (['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'] as $bloodType) {
            $this->actingAs($user)
                ->post(route('patients.store'), $this->validPatientPayload([
                    'identification_number' => 'BT-'.str_replace(['+', '-'], ['P', 'N'], $bloodType),
                    'email' => strtolower(str_replace(['+', '-'], ['p', 'n'], $bloodType)).'@example.test',
                    'blood_type' => $bloodType,
                ]))
                ->assertRedirect(route('patients.index'));

            $this->assertDatabaseHas('patients', [
                'clinic_id' => $clinic->id,
                'blood_type' => $bloodType,
            ]);
        }
    }

    public function test_patient_blood_type_rejects_invalid_values(): void
    {
        $user = $this->userForClinic(Clinic::factory()->create());

        $this->actingAs($user)
            ->from(route('patients.create'))
            ->post(route('patients.store'), $this->validPatientPayload(['blood_type' => 'X+']))
            ->assertRedirect(route('patients.create'))
            ->assertSessionHasErrors('blood_type');
    }

    public function test_membership_medico_scopes_global_administrator_to_linked_patients(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic, 'medico', globalRole: 'administrador');
        $doctor = $this->doctorForUser($clinic, $user);
        $otherDoctor = Doctor::factory()->for($clinic)->create();
        $appointmentPatient = Patient::factory()->for($clinic)->create(['first_name' => 'Cita', 'last_name' => 'Propia']);
        $consultationPatient = Patient::factory()->for($clinic)->create(['first_name' => 'Consulta', 'last_name' => 'Propia']);
        $unlinkedPatient = Patient::factory()->for($clinic)->create(['first_name' => 'Paciente', 'last_name' => 'No Vinculado']);
        $otherDoctorPatient = Patient::factory()->for($clinic)->create(['first_name' => 'Paciente', 'last_name' => 'Otro Doctor']);

        $this->linkPatientByAppointment($clinic, $appointmentPatient, $doctor);
        $this->linkPatientByConsultation($consultationPatient, $doctor);
        $this->linkPatientByAppointment($clinic, $otherDoctorPatient, $otherDoctor);

        $this->actingAs($user)
            ->get(route('patients.index'))
            ->assertOk()
            ->assertSee($appointmentPatient->full_name)
            ->assertSee($consultationPatient->full_name)
            ->assertDontSee($unlinkedPatient->full_name)
            ->assertDontSee($otherDoctorPatient->full_name);

        $this->actingAs($user)
            ->get(route('patients.show', $unlinkedPatient))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('patients.show', $otherDoctorPatient))
            ->assertForbidden();
    }


    public function test_medical_membership_has_no_global_role_bypass(): void
    {
        foreach (['super_admin', 'caja_finanzas', 'recepcionista'] as $globalRole) {
            $clinic = Clinic::factory()->create();
            $user = $this->userForClinic($clinic, 'medico', globalRole: $globalRole);
            $doctor = $this->doctorForUser($clinic, $user);
            $linked = Patient::factory()->for($clinic)->create(['first_name' => $globalRole, 'last_name' => 'Propio']);
            $unlinked = Patient::factory()->for($clinic)->create(['first_name' => $globalRole, 'last_name' => 'Ajeno']);
            $this->linkPatientByAppointment($clinic, $linked, $doctor);

            $this->actingAs($user)
                ->get(route('patients.index'))
                ->assertOk()
                ->assertSee($linked->full_name)
                ->assertDontSee($unlinked->full_name);

            $this->actingAs($user)
                ->get(route('patients.show', $unlinked))
                ->assertForbidden();
        }
    }

    public function test_global_medico_does_not_scope_administrador_or_recepcionista_memberships(): void
    {
        $clinic = Clinic::factory()->create();
        $administrator = $this->userForClinic($clinic, 'administrador', globalRole: 'medico');
        $adminDoctor = $this->doctorForUser($clinic, $administrator);
        $firstPatient = Patient::factory()->for($clinic)->create(['first_name' => 'Admin', 'last_name' => 'Uno']);
        $secondPatient = Patient::factory()->for($clinic)->create(['first_name' => 'Admin', 'last_name' => 'Dos']);
        $this->linkPatientByAppointment($clinic, $firstPatient, $adminDoctor);

        $this->actingAs($administrator)
            ->get(route('patients.index'))
            ->assertOk()
            ->assertSee($firstPatient->full_name)
            ->assertSee($secondPatient->full_name);

        $this->actingAs($administrator)
            ->post(route('patients.store'), $this->validPatientPayload(['identification_number' => 'ADMIN-MEMBER']))
            ->assertRedirect(route('patients.index'));

        $this->actingAs($administrator)
            ->put(route('patients.update', $secondPatient), $this->validPatientPayload([
                'first_name' => 'Actualizado',
                'identification_number' => $secondPatient->identification_number,
            ]))
            ->assertRedirect(route('patients.show', $secondPatient));

        $this->actingAs($administrator)
            ->delete(route('patients.destroy', $secondPatient))
            ->assertRedirect(route('patients.index'));

        $receptionist = $this->userForClinic($clinic, 'recepcionista', globalRole: 'medico');
        $this->actingAs($receptionist)
            ->get(route('patients.index'))
            ->assertOk()
            ->assertSee($firstPatient->full_name);
    }

    public function test_direct_global_permissions_do_not_expand_medical_membership_access(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic, 'medico', globalRole: 'legacy_patient_scope');
        $doctor = $this->doctorForUser($clinic, $user);
        $linked = Patient::factory()->for($clinic)->create(['first_name' => 'Legado', 'last_name' => 'Propio']);
        $unlinked = Patient::factory()->for($clinic)->create(['first_name' => 'Legado', 'last_name' => 'Ajeno']);
        $this->linkPatientByAppointment($clinic, $linked, $doctor);

        $user->givePermissionTo(Permission::findOrCreate('patients.create', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($user)
            ->post(route('patients.store'), $this->validPatientPayload(['identification_number' => 'DIRECT-CREATE']))
            ->assertForbidden();

        $this->actingAs($user)
            ->put(route('patients.update', $unlinked), $this->validPatientPayload([
                'identification_number' => $unlinked->identification_number,
            ]))
            ->assertForbidden();

        $this->actingAs($user)
            ->delete(route('patients.destroy', $unlinked))
            ->assertForbidden();
    }

    public function test_medical_membership_without_local_doctor_does_not_reuse_another_clinic_doctor(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $user = $this->userForClinic($clinicA, 'medico', globalRole: 'legacy_patient_scope');
        $this->attachMembershipRole($user, $clinicB, 'medico');
        $this->doctorForUser($clinicB, $user);
        $patientA = Patient::factory()->for($clinicA)->create(['first_name' => 'Paciente', 'last_name' => 'Clinica A']);

        $this->actingAs($user)
            ->get(route('patients.index'))
            ->assertOk()
            ->assertDontSee($patientA->full_name);

        $this->actingAs($user)
            ->get(route('patients.show', $patientA))
            ->assertForbidden();
    }

    public function test_patient_scope_changes_with_active_clinic_membership(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $user = $this->userForClinic($clinicA, 'medico', globalRole: 'administrador');
        $doctorA = $this->doctorForUser($clinicA, $user);
        $ownA = Patient::factory()->for($clinicA)->create(['first_name' => 'Paciente', 'last_name' => 'Propio A']);
        $otherA = Patient::factory()->for($clinicA)->create(['first_name' => 'Paciente', 'last_name' => 'Ajeno A']);
        $patientB = Patient::factory()->for($clinicB)->create(['first_name' => 'Paciente', 'last_name' => 'Visible B']);
        $this->linkPatientByAppointment($clinicA, $ownA, $doctorA);
        $this->attachMembershipRole($user, $clinicB, 'administrador');

        $this->actingAs($user)
            ->get(route('patients.index'))
            ->assertOk()
            ->assertSee($ownA->full_name)
            ->assertDontSee($otherA->full_name);

        $this->actingAs($user)
            ->get(route('patients.show', $otherA))
            ->assertForbidden();

        $user->forceFill(['current_clinic_id' => $clinicB->id])->save();

        $this->actingAs($user)
            ->get(route('patients.index'))
            ->assertOk()
            ->assertSee($patientB->full_name)
            ->assertDontSee($ownA->full_name);
    }

    public function test_medical_search_and_status_filters_do_not_reveal_unlinked_patients(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic, 'medico', globalRole: 'legacy_patient_scope');
        $doctor = $this->doctorForUser($clinic, $user);
        $visible = Patient::factory()->for($clinic)->create(['first_name' => 'Visible', 'last_name' => 'Activa', 'status' => 'active']);
        $hidden = Patient::factory()->for($clinic)->create(['first_name' => 'Secreto', 'last_name' => 'Exacto', 'status' => 'active']);
        $this->linkPatientByAppointment($clinic, $visible, $doctor);

        $this->actingAs($user)
            ->get(route('patients.index', ['search' => $hidden->identification_number]))
            ->assertOk()
            ->assertDontSee($hidden->full_name);

        $this->actingAs($user)
            ->get(route('patients.index', ['status' => 'active']))
            ->assertOk()
            ->assertSee($visible->full_name)
            ->assertDontSee($hidden->full_name);
    }

    public function test_patient_linked_by_appointment_and_consultation_is_not_duplicated(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic, 'medico', globalRole: 'legacy_patient_scope');
        $doctor = $this->doctorForUser($clinic, $user);
        $patient = Patient::factory()->for($clinic)->create();
        $this->linkPatientByAppointment($clinic, $patient, $doctor);
        $this->linkPatientByConsultation($patient, $doctor);

        $this->actingAs($user)
            ->get(route('patients.index'))
            ->assertOk()
            ->assertViewHas('patients', fn ($patients) => $patients->total() === 1);
    }


    public function test_global_administrator_cannot_update_or_delete_from_medical_membership(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->userForClinic($clinic, 'medico', globalRole: 'administrador');
        $doctor = $this->doctorForUser($clinic, $user);
        $patient = Patient::factory()->for($clinic)->create();
        $this->linkPatientByAppointment($clinic, $patient, $doctor);

        $this->actingAs($user)
            ->put(route('patients.update', $patient), $this->validPatientPayload([
                'identification_number' => $patient->identification_number,
            ]))
            ->assertForbidden();

        $this->actingAs($user)
            ->delete(route('patients.destroy', $patient))
            ->assertForbidden();
    }


    private function userForClinic(Clinic $clinic, string $membershipRole = 'administrador', array $overrides = [], ?string $globalRole = null): User
    {
        $membershipRoleModel = $this->roleWithPermissions($membershipRole);
        $user = User::factory()->create([
            'clinic_id' => $clinic->id,
            'current_clinic_id' => $clinic->id,
            'status' => 'active',
            ...$overrides,
        ]);

        $globalRoleModel = Role::findOrCreate($globalRole ?? $membershipRole, 'web');
        $user->syncRoles([$globalRoleModel]);
        $user->clinics()->syncWithoutDetaching([
            $clinic->id => [
                'role_id' => $membershipRoleModel->id,
                'membership_status' => 'active',
            ],
        ]);

        return $user;
    }

    private function roleWithPermissions(string $role): Role
    {
        $roleModel = Role::findOrCreate($role, 'web');
        $roleModel->syncPermissions(RolePermissions::byRole()[$role] ?? []);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $roleModel;
    }

    private function attachMembershipRole(User $user, Clinic $clinic, string $role): void
    {
        $membershipRole = $this->roleWithPermissions($role);
        $user->clinics()->syncWithoutDetaching([
            $clinic->id => [
                'role_id' => $membershipRole->id,
                'membership_status' => 'active',
            ],
        ]);
    }

    private function doctorForUser(Clinic $clinic, User $user): Doctor
    {
        return Doctor::factory()->for($clinic)->for($user)->create(['status' => 'active']);
    }

    private function linkPatientByAppointment(Clinic $clinic, Patient $patient, Doctor $doctor): void
    {
        Appointment::factory()->create([
            'clinic_id' => $clinic->id,
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
        ]);
    }

    private function linkPatientByConsultation(Patient $patient, Doctor $doctor): void
    {
        Consultation::factory()->create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
        ]);
    }


    /**
     * @return array{0: User, 1: Patient}
     */
    private function userAndOtherClinicPatient(): array
    {
        $clinic = Clinic::factory()->create();
        $otherClinic = Clinic::factory()->create();

        return [
            $this->userForClinic($clinic),
            Patient::factory()->for($otherClinic)->create(),
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validPatientPayload(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Test',
            'last_name' => 'Patient',
            'identification_number' => 'ID-'.fake()->unique()->numerify('######'),
            'birth_date' => '1990-01-15',
            'gender' => 'otro',
            'phone' => '0991234567',
            'email' => fake()->unique()->safeEmail(),
            'address' => 'Guayaquil, Ecuador',
            'blood_type' => 'O+',
            'allergies' => 'Sin alergias conocidas',
            'emergency_contact_name' => 'Contacto Emergencia',
            'emergency_contact_phone' => '0997654321',
            'status' => 'active',
        ], $overrides);
    }
}

