<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Service;
use App\Models\User;
use App\Services\PaymentLegacyInventory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentDomainPhaseOneTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_factory_uses_one_clinic_without_creating_account_access(): void
    {
        $users = User::count();
        $grants = DB::table('branch_user')->count();
        $clinics = Clinic::count();
        $payment = Payment::factory()->create();

        $this->assertSame((int) $payment->clinic_id, (int) $payment->patient->clinic_id);
        $this->assertSame((int) $payment->clinic_id, (int) $payment->service->clinic_id);
        $this->assertNull($payment->appointment_id);
        $this->assertSame($clinics + 1, Clinic::count());
        $this->assertSame($users, User::count());
        $this->assertSame($grants, DB::table('branch_user')->count());
    }

    public function test_explicit_clinic_factory_builds_its_patient_and_service_in_that_clinic(): void
    {
        $clinic = Clinic::factory()->create();
        $payment = Payment::factory()->for($clinic)->create();

        $this->assertSame($clinic->id, $payment->clinic_id);
        $this->assertSame($clinic->id, $payment->patient->clinic_id);
        $this->assertSame($clinic->id, $payment->service->clinic_id);
    }

    public function test_for_appointment_reuses_all_existing_relations_without_extra_records(): void
    {
        $appointment = Appointment::factory()->create();
        $before = [Clinic::count(), Patient::count(), Service::count(), User::count(), DB::table('branch_user')->count()];
        $payment = Payment::factory()->forAppointment($appointment)->create();

        $this->assertSame($appointment->id, $payment->appointment_id);
        $this->assertSame($appointment->clinic_id, $payment->clinic_id);
        $this->assertSame($appointment->patient_id, $payment->patient_id);
        $this->assertSame($appointment->service_id, $payment->service_id);
        $this->assertSame($before, [Clinic::count(), Patient::count(), Service::count(), User::count(), DB::table('branch_user')->count()]);
    }

    public function test_generic_for_appointment_also_derives_consistent_default_relations(): void
    {
        $appointment = Appointment::factory()->create();
        $clinics = Clinic::count();
        $payment = Payment::factory()->for($appointment)->create();

        $this->assertSame($appointment->clinic_id, $payment->clinic_id);
        $this->assertSame($appointment->patient_id, $payment->patient_id);
        $this->assertSame($appointment->service_id, $payment->service_id);
        $this->assertSame($clinics, Clinic::count());
    }

    public function test_factory_preserves_legacy_appointment_without_service(): void
    {
        $appointment = Appointment::factory()->create(['service_id' => null]);
        $services = Service::count();
        $payment = Payment::factory()->forAppointment($appointment)->create();

        $this->assertSame($appointment->clinic_id, $payment->clinic_id);
        $this->assertSame($appointment->patient_id, $payment->patient_id);
        $this->assertNull($payment->service_id);
        $this->assertSame($services, Service::count());
    }

    public function test_factory_still_allows_explicit_invalid_security_fixtures(): void
    {
        $clinic = Clinic::factory()->create();
        $other = Clinic::factory()->create();
        $patient = Patient::factory()->for($other)->create();
        $service = Service::factory()->for($other)->create();
        $payment = Payment::factory()->for($clinic)->create([
            'patient_id' => $patient->id,
            'service_id' => $service->id,
        ]);

        $this->assertSame($clinic->id, $payment->clinic_id);
        $this->assertSame($other->id, $payment->patient->clinic_id);
        $this->assertSame($other->id, $payment->service->clinic_id);
    }

    public function test_plural_relation_reads_all_legacy_rows_without_repair_or_principal_selection(): void
    {
        $appointment = Appointment::factory()->create();
        $rows = Payment::factory()->count(3)->forAppointment($appointment)->create();
        Payment::factory()->forAppointment(Appointment::factory()->create())->create();
        $before = $this->paymentSnapshot();

        $this->assertInstanceOf(HasMany::class, $appointment->payments());
        $this->assertEqualsCanonicalizing($rows->modelKeys(), $appointment->payments->modelKeys());
        $this->assertSame($before, $this->paymentSnapshot());
    }

    public function test_singular_relation_remains_has_one_compatibility_without_claiming_a_principal(): void
    {
        $appointment = Appointment::factory()->create();
        $rows = Payment::factory()->count(2)->forAppointment($appointment)->create();

        $this->assertInstanceOf(HasOne::class, $appointment->payment());
        $this->assertInstanceOf(Payment::class, $appointment->payment);
        $this->assertContains($appointment->payment->id, $rows->modelKeys());
        $this->assertCount(2, $appointment->payments);
    }

    public function test_empty_inventory_has_a_stable_zero_count_contract(): void
    {
        $this->assertSame($this->emptyCounts(), $this->inventory());
    }

    public function test_normal_and_unlinked_payments_are_counted_without_false_mismatches(): void
    {
        $appointment = Appointment::factory()->create();
        Payment::factory()->forAppointment($appointment)->create(['payment_status' => 'paid', 'payment_method' => 'card', 'payment_date' => '2026-10-01 09:30:00']);
        Payment::factory()->create(['payment_method' => 'transfer']);
        $expected = $this->emptyCounts();
        $expected['total_payments'] = 2;
        $expected['linked_to_appointment'] = 1;
        $expected['unlinked_from_appointment'] = 1;
        $expected['by_status']['paid'] = 1;
        $expected['by_status']['pending'] = 1;
        $expected['by_method']['card'] = 1;
        $expected['by_method']['transfer'] = 1;

        $this->assertSame($expected, $this->inventory());
    }

    #[DataProvider('legacyStatuses')]
    public function test_inventory_counts_each_legacy_status(string $status): void
    {
        Payment::factory()->create(['payment_status' => $status, 'payment_date' => '2026-10-01 09:30:00']);

        $this->assertSame(1, $this->inventory()['by_status'][$status]);
        $this->assertSame(1, array_sum($this->inventory()['by_status']));
    }

    public static function legacyStatuses(): array
    {
        return array_map(fn ($status) => [$status], ['pending', 'paid', 'cancelled', 'refunded']);
    }

    #[DataProvider('legacyMethods')]
    public function test_inventory_counts_each_legacy_method(string $method): void
    {
        Payment::factory()->create(['payment_method' => $method]);

        $this->assertSame(1, $this->inventory()['by_method'][$method]);
        $this->assertSame(1, array_sum($this->inventory()['by_method']));
    }

    public static function legacyMethods(): array
    {
        return array_map(fn ($method) => [$method], ['cash', 'card', 'transfer', 'other']);
    }

    public function test_duplicate_inventory_counts_groups_rows_and_any_settled_history(): void
    {
        $pending = Appointment::factory()->create();
        $paid = Appointment::factory()->create();
        $refunded = Appointment::factory()->create();
        Payment::factory()->count(3)->forAppointment($pending)->create();
        Payment::factory()->forAppointment($paid)->create();
        Payment::factory()->forAppointment($paid)->create(['payment_status' => 'paid']);
        Payment::factory()->forAppointment($refunded)->create();
        Payment::factory()->forAppointment($refunded)->create(['payment_status' => 'refunded']);
        Payment::factory()->count(2)->create();
        $counts = $this->inventory();

        $this->assertSame(9, $counts['total_payments']);
        $this->assertSame(3, $counts['appointment_groups_with_multiple_payments']);
        $this->assertSame(7, $counts['rows_in_duplicate_appointment_groups']);
        $this->assertSame(2, $counts['duplicate_groups_with_settled_history']);
    }

    #[DataProvider('undatedSettledStatuses')]
    public function test_inventory_counts_unknown_financial_dates_without_filling_them(string $status): void
    {
        $payment = Payment::factory()->create(['payment_status' => $status, 'payment_date' => null]);
        $before = $this->paymentSnapshot();

        $this->assertSame(1, $this->inventory()[$status.'_without_payment_date']);
        $this->assertNull($payment->fresh()->payment_date);
        $this->assertSame($before, $this->paymentSnapshot());
    }

    public static function undatedSettledStatuses(): array
    {
        return [['paid'], ['refunded']];
    }

    #[DataProvider('nonPositiveAmounts')]
    public function test_inventory_observes_non_positive_amounts_without_changing_them(string $amount): void
    {
        $payment = Payment::factory()->create(['amount' => $amount]);

        $this->assertSame(1, $this->inventory()['non_positive_amount']);
        $this->assertSame($amount, $payment->fresh()->amount);
    }

    public static function nonPositiveAmounts(): array
    {
        return [['0.00'], ['-10.00']];
    }

    #[DataProvider('clinicMismatchRelations')]
    public function test_direct_join_detects_cross_clinic_relations(string $relation, string $metric): void
    {
        $clinic = Clinic::factory()->create();
        $other = Clinic::factory()->create();
        $attributes = match ($relation) {
            'patient' => ['patient_id' => Patient::factory()->for($other)->create()->id],
            'appointment' => ['appointment_id' => Appointment::factory()->for($other)->create()->id],
            'service' => ['service_id' => Service::factory()->for($other)->create()->id],
        };
        Payment::factory()->for($clinic)->create($attributes);
        $before = $this->paymentSnapshot();

        $this->assertSame(1, $this->inventory()[$metric]);
        $this->assertSame($before, $this->paymentSnapshot());
    }

    public static function clinicMismatchRelations(): array
    {
        return [
            ['patient', 'patient_clinic_mismatch'],
            ['appointment', 'appointment_clinic_mismatch'],
            ['service', 'service_clinic_mismatch'],
        ];
    }

    public function test_same_clinic_appointment_patient_mismatch_is_detected(): void
    {
        $appointment = Appointment::factory()->create();
        $otherPatient = Patient::factory()->create(['clinic_id' => $appointment->clinic_id]);
        Payment::factory()->forAppointment($appointment)->create(['patient_id' => $otherPatient->id]);
        $counts = $this->inventory();

        $this->assertSame(1, $counts['appointment_patient_mismatch']);
        $this->assertSame(0, $counts['patient_clinic_mismatch']);
    }

    public function test_same_clinic_appointment_service_mismatch_is_detected(): void
    {
        $appointment = Appointment::factory()->create();
        $otherService = Service::factory()->create(['clinic_id' => $appointment->clinic_id]);
        Payment::factory()->forAppointment($appointment)->create(['service_id' => $otherService->id]);
        $counts = $this->inventory();

        $this->assertSame(1, $counts['appointment_service_mismatch']);
        $this->assertSame(0, $counts['service_clinic_mismatch']);
    }

    public function test_service_mismatch_requires_both_service_ids_to_exist(): void
    {
        $withoutService = Appointment::factory()->create(['service_id' => null]);
        Payment::factory()->forAppointment($withoutService)->create([
            'service_id' => Service::factory()->create(['clinic_id' => $withoutService->clinic_id])->id,
        ]);
        Payment::factory()->forAppointment(Appointment::factory()->create())->create(['service_id' => null]);

        $this->assertSame(0, $this->inventory()['appointment_service_mismatch']);
    }

    public function test_inventory_uses_only_selects_and_preserves_all_payment_attributes(): void
    {
        Payment::factory()->create(['payment_status' => 'refunded', 'amount' => '0.00']);
        $before = $this->paymentSnapshot();
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->inventory();

        $this->assertCount(3, $queries);
        foreach ($queries as $sql) {
            $this->assertMatchesRegularExpression('/^select\b/i', $sql);
            $this->assertStringNotContainsString('for update', strtolower($sql));
        }
        $this->assertSame($before, $this->paymentSnapshot());
        $this->assertSame(0, DB::table('payment_transactions')->count());
    }

    public function test_command_successfully_reports_findings_without_writes_or_personal_data(): void
    {
        $appointment = Appointment::factory()->create();
        Payment::factory()->count(2)->forAppointment($appointment)->create([
            'payment_status' => 'paid', 'notes' => 'PRIVATE_PAYMENT_NOTES_SENTINEL',
            'amount' => '123.45', 'payment_date' => null,
        ]);
        $appointment->patient->update(['first_name' => 'PRIVATE_PATIENT_SENTINEL', 'email' => 'private-sentinel@example.test']);
        $before = $this->paymentSnapshot();
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->assertSame(0, Artisan::call('payments:audit-legacy'));
        $output = Artisan::output();
        $this->assertStringContainsString('appointment_groups_with_multiple_payments', $output);
        $this->assertStringContainsString('paid_without_payment_date', $output);
        foreach (['PRIVATE_PAYMENT_NOTES_SENTINEL', 'PRIVATE_PATIENT_SENTINEL', 'private-sentinel@example.test', '123.45'] as $private) {
            $this->assertStringNotContainsString($private, $output);
        }
        $this->assertCount(3, $queries);
        foreach ($queries as $sql) {
            $this->assertMatchesRegularExpression('/^select\b/i', $sql);
            $this->assertStringNotContainsString('for update', strtolower($sql));
        }
        $this->assertSame($before, $this->paymentSnapshot());
    }

    public function test_json_command_returns_stable_integer_counts_only(): void
    {
        $appointment = Appointment::factory()->create();
        Payment::factory()->count(2)->forAppointment($appointment)->create(['payment_status' => 'paid']);
        $expected = $this->inventory();

        $this->assertSame(0, Artisan::call('payments:audit-legacy', ['--json' => true]));
        $output = Artisan::output();
        $counts = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($expected, $counts);
        $this->assertSame(1, $counts['appointment_groups_with_multiple_payments']);
        foreach ($counts as $value) {
            foreach (is_array($value) ? $value : [$value] as $count) {
                $this->assertIsInt($count);
                $this->assertGreaterThanOrEqual(0, $count);
            }
        }
        $this->assertSame(0, Artisan::call('payments:audit-legacy', ['--json' => true]));
        $this->assertSame($output, Artisan::output());
    }

    public function test_query_failure_does_not_expose_sql_or_connection_details(): void
    {
        DB::partialMock()->shouldReceive('table')->with('payments')->once()->andThrow(
            new QueryException('sqlite', 'PRIVATE_SQL_SENTINEL', [], new PDOException('PRIVATE_CONNECTION_SENTINEL'))
        );

        $this->assertSame(1, Artisan::call('payments:audit-legacy'));
        $output = Artisan::output();
        $this->assertStringContainsString('No se pudo consultar el inventario', $output);
        $this->assertStringNotContainsString('PRIVATE_SQL_SENTINEL', $output);
        $this->assertStringNotContainsString('PRIVATE_CONNECTION_SENTINEL', $output);
    }

    private function inventory(): array
    {
        return app(PaymentLegacyInventory::class)->counts();
    }

    private function paymentSnapshot(): array
    {
        return DB::table('payments')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    private function emptyCounts(): array
    {
        return [
            'total_payments' => 0,
            'linked_to_appointment' => 0,
            'unlinked_from_appointment' => 0,
            'by_status' => ['pending' => 0, 'paid' => 0, 'cancelled' => 0, 'refunded' => 0],
            'by_method' => ['cash' => 0, 'card' => 0, 'transfer' => 0, 'other' => 0],
            'appointment_groups_with_multiple_payments' => 0,
            'rows_in_duplicate_appointment_groups' => 0,
            'duplicate_groups_with_settled_history' => 0,
            'paid_without_payment_date' => 0,
            'refunded_without_payment_date' => 0,
            'non_positive_amount' => 0,
            'patient_clinic_mismatch' => 0,
            'appointment_clinic_mismatch' => 0,
            'service_clinic_mismatch' => 0,
            'appointment_patient_mismatch' => 0,
            'appointment_service_mismatch' => 0,
        ];
    }
}
