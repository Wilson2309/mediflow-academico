<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Service;
use App\Models\User;
use App\Support\RolePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\Support\StructuredBookingFixtures;
use Tests\TestCase;

class StatisticsModuleTest extends TestCase
{
    use RefreshDatabase;
    use StructuredBookingFixtures;

    public function test_administrator_can_open_statistics_and_has_all_seven_indicators(): void
    {
        $user = $this->userWithRole('administrador');

        $response = $this->actingAs($user)
            ->get(route('statistics.index'))
            ->assertOk()
            ->assertSee('Estadísticas')
            ->assertSee('No hay datos registrados para este periodo.');

        $this->assertSame([
            'consultations',
            'appointments',
            'patients',
            'doctors',
            'services',
            'income',
            'payments',
        ], array_keys($response->viewData('indicators')));
    }

    public function test_cashier_can_open_statistics_and_only_has_financial_indicators(): void
    {
        $user = $this->userWithRole('caja_finanzas');

        $response = $this->actingAs($user)
            ->get(route('statistics.index'))
            ->assertOk()
            ->assertSee('Ingresos')
            ->assertDontSee('Consultas registradas');

        $this->assertSame(['income', 'payments'], array_keys($response->viewData('indicators')));

        $json = $this->actingAs($user)
            ->getJson(route('statistics.data', [
                'indicator' => 'income',
                'period' => 'this_month',
                'chart_type' => 'line',
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'indicators')
            ->assertJsonPath('data.indicator', 'income')
            ->assertJsonPath('data.empty', true)
            ->assertJsonPath('data.series', []);

        $this->assertSame(['income', 'payments'], collect($json->json('indicators'))->pluck('key')->all());

        $this->actingAs($user)
            ->getJson(route('statistics.data', [
                'indicator' => 'payments',
                'period' => 'this_month',
                'chart_type' => 'doughnut',
            ]))
            ->assertOk()
            ->assertJsonPath('data.indicator', 'payments');
    }

    public function test_compatible_chart_type_returns_aggregated_data(): void
    {
        $user = $this->userWithRole('administrador');

        $this->actingAs($user)
            ->getJson(route('statistics.data', [
                'indicator' => 'appointments',
                'period' => 'last_7_days',
                'chart_type' => 'doughnut',
            ]))
            ->assertOk()
            ->assertJsonPath('data.indicator', 'appointments')
            ->assertJsonPath('data.chart_type', 'doughnut')
            ->assertJsonPath('data.summary.current', 0)
            ->assertJsonPath('data.summary.previous', 0)
            ->assertJsonPath('data.summary.trend', 'flat')
            ->assertJsonPath('data.empty', true)
            ->assertJsonPath('data.series', []);
    }

    public function test_all_indicators_return_non_empty_aggregated_payloads_for_an_administrator(): void
    {
        $user = $this->userWithRole('administrador');
        $clinic = Clinic::findOrFail($user->current_clinic_id);
        $patient = Patient::factory()->for($clinic)->create(['created_at' => now()]);
        $doctor = Doctor::factory()->for($clinic)->create(['status' => 'active']);
        $service = Service::factory()->for($clinic)->create(['status' => 'active']);
        $appointment = Appointment::factory()->create([
            'clinic_id' => $clinic->id,
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'service_id' => $service->id,
            'appointment_date' => today()->toDateString(),
            'status' => 'completed',
        ]);
        Consultation::factory()->create([
            'appointment_id' => $appointment->id,
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'consultation_date' => now(),
        ]);
        Payment::factory()->create([
            'clinic_id' => $clinic->id,
            'patient_id' => $patient->id,
            'appointment_id' => $appointment->id,
            'service_id' => $service->id,
            'amount' => 80,
            'payment_status' => 'paid',
            'payment_method' => 'cash',
            'payment_date' => now(),
        ]);
        Payment::factory()->create([
            'clinic_id' => $clinic->id,
            'patient_id' => $patient->id,
            'service_id' => $service->id,
            'amount' => 20,
            'payment_status' => 'pending',
            'payment_method' => 'transfer',
            'payment_date' => null,
            'created_at' => now(),
        ]);

        $chartTypes = [
            'consultations' => 'line',
            'appointments' => 'doughnut',
            'patients' => 'bar',
            'doctors' => 'bar',
            'services' => 'bar',
            'income' => 'line',
            'payments' => 'doughnut',
        ];

        foreach ($chartTypes as $indicator => $chartType) {
            $response = $this->actingAs($user)
                ->getJson(route('statistics.data', [
                    'scope' => 'legacy',
                    'indicator' => $indicator,
                    'period' => 'this_month',
                    'chart_type' => $chartType,
                ]))
                ->assertOk()
                ->assertJsonPath('data.indicator', $indicator)
                ->assertJsonMissingPath('data.series.0.patient_name')
                ->assertJsonMissingPath('data.series.0.email')
                ->assertJsonMissingPath('data.series.0.diagnosis');

            $this->assertFalse($response->json('data.empty'), "Indicator {$indicator} unexpectedly returned an empty payload.");
            $this->assertNotEmpty($response->json('data.series'));
            $this->assertLessThanOrEqual(4, count($response->json('data.insights')));
        }
    }

    private function userWithRole(string $roleName): User
    {
        $clinic = Clinic::factory()->create();
        $role = Role::findByName($roleName, 'web');
        $this->assertEqualsCanonicalizing(RolePermissions::byRole()[$roleName], $role->permissions->pluck('name')->all());

        $user = User::factory()->create([
            'clinic_id' => $clinic->id,
            'current_clinic_id' => $clinic->id,
            'status' => 'active',
        ]);
        $user->clinics()->updateExistingPivot($clinic->id, [
            'role_id' => $role->id,
            'membership_status' => 'active',
        ]);
        $user->syncRoles([$roleName]);

        $this->grantClinicBranches($user);

        return $user;
    }
}
