<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Service;
use App\Models\Specialty;
use App\Models\User;
use App\Support\RolePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\Support\StructuredBookingFixtures;
use Tests\TestCase;

class AppointmentClinicUiTest extends TestCase
{
    use RefreshDatabase;
    use StructuredBookingFixtures;

    public function test_global_administrator_with_medical_membership_does_not_escalate_appointment_controls(): void
    {
        $clinic = $this->activeClinic();
        $user = $this->userWithMembershipRole($clinic, 'medico', 'administrador');
        $appointment = $this->appointmentForClinic($clinic, $this->doctorForUser($clinic, $user));

        $this->actingAs($user)
            ->get(route('appointments.index'))
            ->assertOk()
            ->assertSee($appointment->patient->full_name)
            ->assertDontSee(route('appointments.create', [], false), false)
            ->assertDontSee(route('appointments.edit', $appointment, false), false)
            ->assertDontSee('<form method="POST" action="'.route('appointments.destroy', $appointment).'"', false);

        $this->actingAs($user)
            ->get(route('appointments.show', $appointment, false))
            ->assertOk()
            ->assertDontSee(route('appointments.edit', $appointment, false), false);
    }

    public function test_global_medico_with_administrator_membership_receives_appointment_controls(): void
    {
        $clinic = $this->activeClinic();
        $user = $this->userWithMembershipRole($clinic, 'administrador', 'medico');
        $appointment = $this->appointmentForClinic($clinic);

        $this->actingAs($user)
            ->get(route('appointments.index'))
            ->assertOk()
            ->assertSee(route('appointments.create', [], false), false)
            ->assertSee(route('appointments.edit', $appointment, false), false)
            ->assertSee('<form method="POST" action="'.route('appointments.destroy', $appointment).'"', false);

        $this->actingAs($user)
            ->get(route('appointments.show', $appointment, false))
            ->assertOk()
            ->assertSee(route('appointments.edit', $appointment, false), false);
    }

    public function test_direct_permissions_do_not_expand_limited_appointment_membership_or_financial_data(): void
    {
        $clinic = $this->activeClinic();
        $user = $this->userWithMembershipRole($clinic, 'solo_citas', 'rol_irrelevante', ['appointments.view']);
        $appointment = $this->appointmentForClinic($clinic);
        $payment = Payment::factory()->forAppointment($appointment)->create([
            'amount' => 77,
            'payment_method' => 'card',
            'payment_status' => 'paid',
            'payment_date' => now(),
        ]);
        $consultation = Consultation::factory()->forAppointment($appointment)->create();
        $user->givePermissionTo([
            'appointments.create', 'appointments.update', 'appointments.delete', 'payments.view', 'consultations.view',
        ]);

        $this->actingAs($user)
            ->get(route('appointments.index'))
            ->assertOk()
            ->assertSee($appointment->patient->full_name)
            ->assertDontSee(route('appointments.create', [], false), false)
            ->assertDontSee(route('appointments.edit', $appointment, false), false)
            ->assertDontSee('<form method="POST" action="'.route('appointments.destroy', $appointment).'"', false);

        $this->actingAs($user)
            ->get(route('appointments.show', $appointment, false))
            ->assertOk()
            ->assertSee('Pagado')
            ->assertDontSee('$77.00')
            ->assertDontSee('Método')
            ->assertDontSee('Fecha de pago')
            ->assertDontSee(route('payments.show', $payment, false), false)
            ->assertDontSee(route('consultations.show', $consultation, false), false);
    }

    public function test_view_only_membership_shows_only_the_appointment_view_link(): void
    {
        $clinic = $this->activeClinic();
        $user = $this->userWithMembershipRole($clinic, 'solo_ver_citas', 'rol_irrelevante', ['appointments.view']);
        $appointment = $this->appointmentForClinic($clinic);

        $this->actingAs($user)
            ->get(route('appointments.index'))
            ->assertOk()
            ->assertSee($appointment->patient->full_name)
            ->assertDontSee(route('appointments.create', [], false), false)
            ->assertDontSee(route('appointments.edit', $appointment, false), false)
            ->assertDontSee('<form method="POST" action="'.route('appointments.destroy', $appointment).'"', false);
    }

    public function test_update_only_membership_shows_edit_without_create_or_delete(): void
    {
        $clinic = $this->activeClinic();
        $user = $this->userWithMembershipRole($clinic, 'editar_citas', 'rol_irrelevante', ['appointments.view', 'appointments.update']);
        $appointment = $this->appointmentForClinic($clinic);

        $this->actingAs($user)
            ->get(route('appointments.index'))
            ->assertOk()
            ->assertSee(route('appointments.edit', $appointment, false), false)
            ->assertDontSee(route('appointments.create', [], false), false)
            ->assertDontSee('<form method="POST" action="'.route('appointments.destroy', $appointment).'"', false);
    }

    public function test_membership_payments_view_reveals_payment_details_and_link(): void
    {
        $clinic = $this->activeClinic();
        $user = $this->userWithMembershipRole($clinic, 'ver_pagos_citas', 'rol_irrelevante', ['appointments.view', 'payments.view']);
        $appointment = $this->appointmentForClinic($clinic);
        $payment = Payment::factory()->forAppointment($appointment)->create([
            'amount' => 88,
            'payment_method' => 'transfer',
            'payment_status' => 'paid',
            'payment_date' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('appointments.show', $appointment, false))
            ->assertOk()
            ->assertSee('$88.00')
            ->assertSee('Método')
            ->assertSee('Fecha de pago')
            ->assertSee(route('payments.show', $payment, false), false);
    }

    public function test_membership_consultations_view_reveals_existing_consultation_but_direct_permission_does_not(): void
    {
        $clinic = $this->activeClinic();
        $appointment = $this->appointmentForClinic($clinic);
        $consultation = Consultation::factory()->forAppointment($appointment)->create();
        $authorized = $this->userWithMembershipRole($clinic, 'ver_consultas_citas', 'rol_irrelevante', ['appointments.view', 'consultations.view']);
        $directOnly = $this->userWithMembershipRole($clinic, 'sin_consultas_citas', 'rol_irrelevante_dos', ['appointments.view']);
        $directOnly->givePermissionTo('consultations.view');

        $this->actingAs($authorized)
            ->get(route('appointments.show', $appointment, false))
            ->assertOk()
            ->assertSee(route('consultations.show', $consultation, false), false);

        $this->actingAs($directOnly)
            ->get(route('appointments.show', $appointment, false))
            ->assertOk()
            ->assertDontSee(route('consultations.show', $consultation, false), false);
    }

    public function test_multiclinic_appointment_controls_follow_the_current_clinic_membership(): void
    {
        $clinicA = $this->activeClinic();
        $clinicB = $this->activeClinic();
        $user = $this->userWithMembershipRole($clinicA, 'medico', 'rol_irrelevante');
        $appointmentA = $this->appointmentForClinic($clinicA, $this->doctorForUser($clinicA, $user));
        $administratorRole = $this->roleWithPermissions('administrador', RolePermissions::byRole()['administrador']);
        $user->clinics()->syncWithoutDetaching([
            $clinicB->id => ['role_id' => $administratorRole->id, 'membership_status' => 'active'],
        ]);
        $appointmentB = $this->appointmentForClinic($clinicB);

        $this->actingAs($user)
            ->get(route('appointments.index'))
            ->assertOk()
            ->assertSee($appointmentA->patient->full_name)
            ->assertDontSee(route('appointments.create', [], false), false)
            ->assertDontSee(route('appointments.edit', $appointmentA, false), false);

        $user->forceFill(['current_clinic_id' => $clinicB->id])->save();
        $user->branches()->syncWithoutDetaching([$clinicB->primaryBranch()->sole()->id => ['clinic_id' => $clinicB->id]]);

        $this->actingAs($user)
            ->get(route('appointments.index'))
            ->assertOk()
            ->assertSee($appointmentB->patient->full_name)
            ->assertSee(route('appointments.create', [], false), false)
            ->assertSee(route('appointments.edit', $appointmentB, false), false)
            ->assertSee('<form method="POST" action="'.route('appointments.destroy', $appointmentB).'"', false);
    }

    private function activeClinic(): Clinic
    {
        return Clinic::factory()->create(['status' => 'active']);
    }

    /** @param array<int, string> $permissions */
    private function userWithMembershipRole(Clinic $clinic, string $membershipRole, string $globalRole, ?array $permissions = null): User
    {
        $membership = $this->roleWithPermissions($membershipRole, $permissions ?? RolePermissions::byRole()[$membershipRole] ?? []);
        $global = $this->roleWithPermissions($globalRole, RolePermissions::byRole()[$globalRole] ?? []);
        $user = User::factory()->create([
            'clinic_id' => $clinic->id,
            'current_clinic_id' => $clinic->id,
            'status' => 'active',
        ]);
        $user->syncRoles([$global]);
        $user->clinics()->syncWithoutDetaching([
            $clinic->id => ['role_id' => $membership->id, 'membership_status' => 'active'],
        ]);

        $this->grantClinicBranches($user);

        return $user;
    }

    /** @param array<int, string> $permissions */
    private function roleWithPermissions(string $name, array $permissions): Role
    {
        $role = Role::findOrCreate($name, 'web');
        $role->syncPermissions($permissions);

        return $role;
    }

    private function doctorForUser(Clinic $clinic, User $user): Doctor
    {
        return Doctor::factory()
            ->for($clinic)
            ->for($user)
            ->for(Specialty::factory()->create())
            ->create(['status' => 'active']);
    }

    private function appointmentForClinic(Clinic $clinic, ?Doctor $doctor = null): Appointment
    {
        $patient = Patient::factory()->for($clinic)->create();
        $doctor ??= Doctor::factory()
            ->for($clinic)
            ->for(User::factory()->create(['clinic_id' => $clinic->id]))
            ->for(Specialty::factory()->create())
            ->create(['status' => 'active']);
        $service = Service::factory()->for($clinic)->create();
        $doctor->services()->syncWithoutDetaching([$service->id]);

        return Appointment::factory()
            ->for($clinic)
            ->for($patient)
            ->for($doctor)
            ->for($service)
            ->create(['status' => 'scheduled']);
    }
}
