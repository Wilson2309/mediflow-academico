<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Service;
use App\Models\User;
use App\Services\AppointmentBookingService;
use App\Services\DoctorManagementService;
use App\Services\DoctorScheduleService;
use App\Services\ServiceBranchManagementService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AppointmentStructuredBookingTest extends TestCase
{
    use RefreshDatabase;

    private Clinic $clinic;

    private User $actor;

    private Branch $center;

    private Branch $north;

    private Doctor $doctor;

    private Service $service;

    private Patient $patient;

    private AppointmentBookingService $booking;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 11, 1)->startOfDay());
        $this->clinic = Clinic::factory()->create(['status' => 'active']);
        $this->center = $this->clinic->primaryBranch()->sole();
        $this->north = Branch::factory()->for($this->clinic)->create(['name' => 'Norte', 'status' => 'active']);
        $this->actor = User::factory()->create(['clinic_id' => $this->clinic->id, 'current_clinic_id' => $this->clinic->id, 'status' => 'active']);
        $this->actor->clinics()->updateExistingPivot($this->clinic->id, ['role_id' => Role::findByName('administrador')->id, 'membership_status' => 'active']);
        $this->actor->branches()->syncWithoutDetaching([$this->center->id => ['clinic_id' => $this->clinic->id], $this->north->id => ['clinic_id' => $this->clinic->id]]);
        $this->doctor = Doctor::factory()->for($this->clinic)->withBranches([$this->center, $this->north])->create(['status' => 'active']);
        $this->service = Service::factory()->for($this->clinic)->withBranches([$this->center, $this->north])->create(['duration_minutes' => 30, 'price' => 40, 'status' => 'active']);
        $this->doctor->services()->attach($this->service);
        $this->patient = Patient::factory()->for($this->clinic)->create();
        foreach ([$this->center, $this->north] as $branch) {
            foreach ([['08:00', '12:00'], ['14:00', '18:00']] as [$start, $end]) {
                DoctorSchedule::forceCreate(['clinic_id' => $this->clinic->id, 'doctor_id' => $this->doctor->id,
                    'branch_id' => $branch->id, 'weekday' => 1, 'start_time' => $start, 'end_time' => $end, 'status' => 'active']);
            }
        }
        $this->booking = app(AppointmentBookingService::class);
        $this->actingAs($this->actor);
        $this->actor->refresh();
    }

    private function payload(array $values = []): array
    {
        return array_replace(['branch_id' => $this->center->id, 'patient_id' => $this->patient->id,
            'doctor_id' => $this->doctor->id, 'service_id' => $this->service->id, 'appointment_date' => '2026-11-02',
            'start_time' => '09:00', 'status' => 'scheduled'], $values);
    }

    private function slots(array $values = []): array
    {
        return $this->booking->availability($this->actor, array_replace(['branch_id' => $this->center->id,
            'doctor_id' => $this->doctor->id, 'service_id' => $this->service->id, 'date' => '2026-11-02'], $values));
    }

    private function legacy(array $values = []): Appointment
    {
        return Appointment::factory()->for($this->clinic)->for($this->patient)->for($this->doctor)->for($this->service)
            ->create(array_replace(['appointment_date' => '2026-11-02', 'start_time' => '09:00', 'end_time' => '09:30', 'status' => 'scheduled'], $values));
    }

    public function test_create_persists_explicit_branch_server_duration_payment_and_minimal_audit_atomically(): void
    {
        $before = $this->actor->getRawOriginal();
        $grants = DB::table('branch_user')->get()->toJson();
        $this->post(route('appointments.store'), $this->payload(['end_time' => '09:05', 'reason' => 'Private reason', 'notes' => 'Private notes']))->assertSessionHasNoErrors()->assertRedirect(route('appointments.index'));
        $row = Appointment::sole();
        $this->assertSame((int) $this->center->id, (int) $row->branch_id);
        $this->assertSame('09:30', substr($row->end_time, 0, 5));
        $this->assertDatabaseHas('payments', ['appointment_id' => $row->id, 'payment_status' => 'pending', 'amount' => 40]);
        $audit = AuditLog::where('action', 'appointment.created')->sole();
        $this->assertSame($row->id, $audit->new_values['appointment_id']);
        $this->assertArrayNotHasKey('reason', $audit->new_values);
        $this->assertArrayNotHasKey('notes', $audit->new_values);
        $this->assertEquals($before, $this->actor->fresh()->getRawOriginal());
        $this->assertSame($grants, DB::table('branch_user')->get()->toJson());
        $this->assertNull($this->doctor->user_id);
    }

    public static function invalidFields(): array
    {
        $cases = [];
        foreach (['branch_id', 'service_id', 'doctor_id', 'patient_id'] as $field) {
            foreach ([null, [], ['nested' => ['id' => 1]], (object) ['id' => 1], 'forged', -1] as $key => $value) {
                $cases[$field.' '.$key] = [$field, $value];
            }
        }
        $cases['clinic forged'] = ['clinic_id', 999];

        return $cases;
    }

    #[DataProvider('invalidFields')]
    public function test_untrusted_new_booking_ids_fail_without_persistence(string $field, mixed $value): void
    {
        $this->from(route('appointments.create'))->postJson(route('appointments.store'), $this->payload([$field => $value]))
            ->assertRedirect()->assertSessionHasErrors($field);
        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public static function invalidConfiguration(): array
    {
        return array_map(fn ($case) => [$case], ['doctor inactive', 'service inactive', 'doctor branch', 'service branch', 'doctor service', 'schedule inactive', 'no schedules']);
    }

    #[DataProvider('invalidConfiguration')]
    public function test_backend_requires_every_operational_relationship(string $case): void
    {
        match ($case) {
            'doctor inactive' => $this->doctor->update(['status' => 'inactive']),
            'service inactive' => $this->service->update(['status' => 'inactive']),
            'doctor branch' => $this->doctor->branches()->detach(),
            'service branch' => $this->service->branches()->detach(),
            'doctor service' => $this->doctor->services()->detach(),
            'schedule inactive' => DoctorSchedule::query()->update(['status' => 'inactive']),
            'no schedules' => DoctorSchedule::query()->delete(),
        };
        $this->post(route('appointments.store'), $this->payload())->assertSessionHasErrors();
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_slots_use_independent_blocks_weekday_and_15_minute_increment_without_fallback(): void
    {
        $this->service->update(['duration_minutes' => 60]);
        $slots = $this->slots()['available_slots'];
        $this->assertContains('11:00', $slots);
        $this->assertNotContains('11:15', $slots);
        $this->assertNotContains('12:00', $slots);
        $this->assertContains('14:00', $slots);
        $this->assertSame([], $this->slots(['date' => '2026-11-03'])['available_slots']);
        DoctorSchedule::where('branch_id', $this->center->id)->delete();
        $this->assertSame([], $this->slots()['available_slots']);
    }

    public static function invalidTimes(): array
    {
        return [['07:00', 30], ['11:45', 30], ['11:30', 180], ['09:07', 30], ['23:45', 60]];
    }

    #[DataProvider('invalidTimes')]
    public function test_manual_start_cannot_bypass_single_block_or_step(string $start, int $duration): void
    {
        $this->service->update(['duration_minutes' => $duration]);
        $this->post(route('appointments.store'), $this->payload(['start_time' => $start]))->assertSessionHasErrors('start_time');
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_adjacent_blocks_are_not_merged_and_each_step_is_anchored_to_its_block(): void
    {
        DoctorSchedule::where('branch_id', $this->center->id)->delete();
        foreach ([['08:10', '12:10'], ['12:10', '16:10']] as [$start, $end]) {
            DoctorSchedule::forceCreate(['clinic_id' => $this->clinic->id, 'doctor_id' => $this->doctor->id,
                'branch_id' => $this->center->id, 'weekday' => 1, 'start_time' => $start, 'end_time' => $end, 'status' => 'active']);
        }
        $this->service->update(['duration_minutes' => 60]);
        $slots = $this->slots()['available_slots'];
        $this->assertContains('08:10', $slots);
        $this->assertContains('08:25', $slots);
        $this->assertNotContains('11:25', $slots);
        $this->assertContains('12:10', $slots);
    }

    public static function conflictStates(): array
    {
        return [['scheduled', true], ['confirmed', true], ['cancelled', false], ['no_show', false], ['completed', false]];
    }

    #[DataProvider('conflictStates')]
    public function test_global_conflicts_include_unknown_branch_but_only_blocking_states(string $status, bool $blocks): void
    {
        $this->legacy(['status' => $status]);
        $this->assertSame(! $blocks, in_array('09:00', $this->slots()['available_slots'], true));
        $this->assertContains('09:30', $this->slots()['available_slots']);
    }

    public function test_partial_actor_cannot_read_other_branch_but_its_conflict_blocks_without_details(): void
    {
        $row = $this->booking->save($this->actor, $this->payload(['branch_id' => $this->north->id]));
        $this->actor->branches()->detach($this->north);
        $this->get(route('appointments.show', $row))->assertNotFound();
        $this->get(route('appointments.edit', $row))->assertNotFound();
        $this->put(route('appointments.update', $row), ['notes' => 'forged'])->assertNotFound();
        $this->delete(route('appointments.destroy', $row))->assertNotFound();
        $this->assertNotContains('09:00', $this->slots()['available_slots']);
        $this->assertArrayNotHasKey('unavailable_slots', $this->slots());
        $this->get(route('appointments.availability', ['branch_id' => $this->north->id, 'service_id' => $this->service->id,
            'doctor_id' => $this->doctor->id, 'date' => '2026-11-02']))->assertNotFound();
        $this->get(route('appointments.index'))->assertOk()->assertDontSee('forged');
        $this->assertNull($row->fresh()->notes);
    }

    public function test_legacy_notes_remain_legacy_but_reschedule_requires_explicit_branch_and_service(): void
    {
        $row = $this->legacy(['service_id' => null]);
        $this->put(route('appointments.update', $row), ['notes' => 'Administrative'])->assertSessionHasNoErrors();
        $this->assertNull($row->fresh()->branch_id);
        $this->assertNull($row->fresh()->service_id);
        $this->put(route('appointments.update', $row), ['start_time' => '10:00'])->assertSessionHasErrors('branch_id');
        $this->put(route('appointments.update', $row), $this->payload(['start_time' => '10:00']))->assertSessionHasNoErrors();
        $this->assertSame((int) $this->center->id, (int) $row->fresh()->branch_id);
    }

    public static function histories(): array
    {
        return [['consultation'], ['paid'], ['refunded']];
    }

    #[DataProvider('histories')]
    public function test_branch_change_preserves_clinical_and_settled_history(string $type): void
    {
        $row = $this->booking->save($this->actor, $this->payload());
        if ($type === 'consultation') {
            Consultation::factory()->for($row->patient)->for($row->doctor)->for($row)->create();
        } else {
            Payment::factory()->for($row->clinic)->for($row->patient)->for($row)->create(['payment_status' => $type]);
        }
        $before = $row->fresh()->getRawOriginal();
        $this->put(route('appointments.update', $row), ['branch_id' => $this->north->id])->assertSessionHasErrors('appointment');
        $this->assertEquals($before, $row->fresh()->getRawOriginal());
        $this->put(route('appointments.update', $row), ['notes' => 'Administrative'])->assertSessionHasNoErrors();
    }

    public function test_reactivation_rechecks_conflicts_and_terminal_reprogram_requires_transition(): void
    {
        $row = $this->legacy(['status' => 'cancelled', 'branch_id' => $this->center->id]);
        $this->put(route('appointments.update', $row), ['start_time' => '10:00'])->assertSessionHasErrors('appointment');
        $this->booking->save($this->actor, $this->payload());
        $this->put(route('appointments.update', $row), ['status' => 'scheduled'])->assertSessionHasErrors('start_time');
        $this->assertSame('cancelled', $row->fresh()->status);
    }

    public function test_revoked_grant_after_get_is_revalidated_without_writing_anything(): void
    {
        $this->get(route('appointments.create'))->assertOk();
        $before = $this->actor->getRawOriginal();
        $this->actor->branches()->detach($this->center);
        $this->post(route('appointments.store'), $this->payload())->assertNotFound();
        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertEquals($before, $this->actor->fresh()->getRawOriginal());
    }

    public function test_read_endpoints_do_not_change_context_and_do_not_require_doctors_view(): void
    {
        $role = Role::findOrCreate('booking-only');
        $role->givePermissionTo(['appointments.create', 'appointments.view', 'appointments.update']);
        $this->actor->clinics()->updateExistingPivot($this->clinic->id, ['role_id' => $role->id]);
        $before = $this->actor->getRawOriginal();
        $this->get(route('appointments.services.search', ['branch_id' => $this->center->id]))->assertOk()->assertJsonFragment(['id' => $this->service->id]);
        $this->get(route('appointments.doctors.search', ['branch_id' => $this->center->id, 'service_id' => $this->service->id]))->assertOk()->assertJsonFragment(['label' => $this->doctor->name]);
        $this->assertNotEmpty($this->slots()['available_slots']);
        $this->assertEquals($before, $this->actor->fresh()->getRawOriginal());
    }

    public function test_pending_commitments_protect_service_and_schedule_configuration(): void
    {
        $row = $this->booking->save($this->actor, $this->payload());
        foreach ([['branch_ids' => []], ['doctor_ids' => []], ['status' => 'inactive']] as $change) {
            try {
                app(ServiceBranchManagementService::class)->save($this->actor, $change, $this->service);
                $this->fail('Pending commitment was invalidated.');
            } catch (ValidationException) {
                $this->assertCount(2, $this->service->fresh()->branches);
                $this->assertCount(1, $this->service->fresh()->doctors);
            }
        }
        $block = $this->doctor->schedules()->where('branch_id', $this->center->id)->orderBy('start_time')->first();
        try {
            app(DoctorScheduleService::class)->save($this->actor, $this->doctor, ['branch_id' => $this->center->id,
                'weekday' => 1, 'start_time' => '10:00', 'end_time' => '12:00', 'status' => 'active'], $block->id);
            $this->fail('Schedule no longer contains its appointment.');
        } catch (ValidationException) {
            $this->assertSame('08:00', substr($block->fresh()->start_time, 0, 5));
        }
        $this->booking->save($this->actor, ['status' => 'cancelled'], $row);
        app(ServiceBranchManagementService::class)->save($this->actor, ['branch_ids' => []], $this->service);
        $this->assertCount(0, $this->service->fresh()->branches);
        $this->assertDatabaseHas('appointments', ['id' => $row->id, 'branch_id' => $this->center->id]);
    }

    public static function foreignIds(): array
    {
        return [['patient_id'], ['doctor_id'], ['service_id'], ['branch_id']];
    }

    #[DataProvider('foreignIds')]
    public function test_foreign_clinic_ids_cannot_book_or_change_existing_rows(string $field): void
    {
        $foreign = Clinic::factory()->create();
        $id = match ($field) {
            'patient_id' => Patient::factory()->for($foreign)->create()->id,
            'doctor_id' => Doctor::factory()->for($foreign)->create()->id,
            'service_id' => Service::factory()->for($foreign)->create()->id,
            'branch_id' => $foreign->primaryBranch()->sole()->id,
        };
        $row = $this->booking->save($this->actor, $this->payload());
        $before = $row->fresh()->getRawOriginal();
        foreach ([['POST', route('appointments.store'), $this->payload()], ['PUT', route('appointments.update', $row), []]] as [$method, $url, $data]) {
            $response = $this->json($method, $url, array_replace($data, [$field => $id]));
            $field === 'branch_id' ? $response->assertNotFound() : $response->assertSessionHasErrors($field);
        }
        $this->assertEquals($before, $row->fresh()->getRawOriginal());
        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('payments', 1);
    }

    public static function deniedContexts(): array
    {
        return [['branch grant'], ['branch inactive'], ['membership inactive'], ['clinic inactive'], ['platform role']];
    }

    #[DataProvider('deniedContexts')]
    public function test_current_authorization_is_required_for_booking(string $case): void
    {
        match ($case) {
            'branch grant' => $this->actor->branches()->detach(),
            'branch inactive' => $this->center->update(['status' => 'inactive']),
            'membership inactive' => $this->actor->clinics()->updateExistingPivot($this->clinic->id, ['membership_status' => 'inactive']),
            'clinic inactive' => $this->clinic->update(['status' => 'inactive']),
            'platform role' => $this->actor->clinics()->updateExistingPivot($this->clinic->id, ['role_id' => Role::findByName('super_admin')->id]),
        };
        try {
            $this->booking->save($this->actor, $this->payload());
            $this->fail('Unauthorized write succeeded.');
        } catch (HttpExceptionInterface $error) {
            $this->assertContains($error->getStatusCode(), [403, 404]);
        } catch (ModelNotFoundException) {
            $this->assertTrue(in_array($case, ['branch grant', 'branch inactive'], true));
        }
        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public static function malformedAvailability(): array
    {
        $cases = [];
        foreach (['branch_id', 'doctor_id', 'service_id', 'appointment_id', 'date'] as $field) {
            foreach ([[], ['nested' => ['id' => 1]], (object) ['id' => 1]] as $i => $value) {
                $cases[$field.' '.$i] = [$field, $value];
            }
        }

        return $cases;
    }

    #[DataProvider('malformedAvailability')]
    public function test_availability_malformed_payloads_are_controlled(string $field, mixed $value): void
    {
        $this->json('GET', route('appointments.availability'), array_replace(['branch_id' => $this->center->id,
            'service_id' => $this->service->id, 'doctor_id' => $this->doctor->id, 'date' => '2026-11-02'], [$field => $value]))
            ->assertRedirect()->assertSessionHasErrors($field);
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_update_only_actor_can_render_and_use_lookups_without_create_or_doctors_permission(): void
    {
        $row = $this->booking->save($this->actor, $this->payload());
        $role = Role::findOrCreate('edit-appointments-only');
        $role->givePermissionTo(['appointments.update', 'appointments.view']);
        $this->actor->clinics()->updateExistingPivot($this->clinic->id, ['role_id' => $role->id]);
        $this->get(route('appointments.edit', $row))->assertOk()->assertSee($this->doctor->name);
        $this->get(route('appointments.services.search', ['branch_id' => $this->center->id]))->assertOk();
        $this->assertContains('09:00', $this->slots(['appointment_id' => $row->id])['available_slots']);
        $this->post(route('appointments.store'), $this->payload())->assertForbidden();
    }

    public function test_exclusion_never_hides_another_branchs_appointment_or_another_row(): void
    {
        $own = $this->booking->save($this->actor, $this->payload());
        $other = $this->booking->save($this->actor, $this->payload(['branch_id' => $this->north->id, 'start_time' => '10:00']));
        $this->actor->branches()->detach($this->north);
        $slots = $this->slots(['appointment_id' => $own->id])['available_slots'];
        $this->assertContains('09:00', $slots);
        $this->assertNotContains('10:00', $slots);
        $this->get(route('appointments.availability', ['branch_id' => $this->center->id, 'service_id' => $this->service->id,
            'doctor_id' => $this->doctor->id, 'date' => '2026-11-02', 'appointment_id' => $other->id]))->assertNotFound();
    }

    public function test_reschedule_changes_branch_with_current_contract_and_recalculates_pending_payment(): void
    {
        $row = $this->booking->save($this->actor, $this->payload());
        $this->service->update(['duration_minutes' => 60, 'price' => 75]);
        $this->put(route('appointments.update', $row), ['branch_id' => $this->north->id, 'start_time' => '10:00', 'end_time' => '16:00'])
            ->assertSessionHasNoErrors();
        $this->assertSame('11:00', substr($row->fresh()->end_time, 0, 5));
        $this->assertSame((int) $this->north->id, (int) $row->fresh()->branch_id);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('payments', ['appointment_id' => $row->id, 'payment_status' => 'pending', 'amount' => 75]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'appointment.branch_changed', 'auditable_id' => $row->id]);
    }

    public function test_reactivation_cannot_rewrite_settled_interval_after_service_duration_change(): void
    {
        $row = $this->booking->save($this->actor, $this->payload());
        $row->payment->update(['payment_status' => 'paid']);
        $this->booking->save($this->actor, ['status' => 'cancelled'], $row);
        $this->service->update(['duration_minutes' => 60]);
        $before = $row->fresh()->getRawOriginal();
        $this->put(route('appointments.update', $row), ['status' => 'scheduled'])->assertSessionHasErrors('appointment');
        $this->assertEquals($before, $row->fresh()->getRawOriginal());
    }

    public function test_doctor_detach_and_inactivation_preserve_future_unknown_branch_commitments(): void
    {
        $row = $this->legacy();
        DoctorSchedule::query()->update(['status' => 'inactive']);
        foreach ([['branch_ids' => []], ['status' => 'inactive']] as $change) {
            try {
                app(DoctorManagementService::class)->save($this->actor, array_replace($this->doctor->only(['name', 'status', 'consultation_fee']), $change), $this->doctor);
                $this->fail('Doctor commitment lost.');
            } catch (ValidationException) {
                $this->assertCount(2, $this->doctor->fresh()->branches);
                $this->assertSame('active', $this->doctor->fresh()->status);
            }
        }
        $this->booking->save($this->actor, ['status' => 'cancelled'], $row);
        app(DoctorManagementService::class)->save($this->actor, array_replace($this->doctor->only(['name', 'status', 'consultation_fee']), ['branch_ids' => []]), $this->doctor);
        $this->assertCount(0, $this->doctor->fresh()->branches);
        $this->assertNull($row->fresh()->branch_id);
    }

    public function test_schedule_deactivation_blocks_pending_then_allows_terminal_cleanup(): void
    {
        $row = $this->booking->save($this->actor, $this->payload());
        $block = $this->doctor->schedules()->where('branch_id', $this->center->id)->orderBy('start_time')->first();
        $data = ['branch_id' => $this->center->id, 'weekday' => 1, 'start_time' => '08:00', 'end_time' => '12:00', 'status' => 'inactive'];
        try {
            app(DoctorScheduleService::class)->save($this->actor, $this->doctor, $data, $block->id);
            $this->fail('Pending appointment lost its schedule.');
        } catch (ValidationException) {
            $this->assertSame('active', $block->fresh()->status);
        }
        $this->booking->save($this->actor, ['status' => 'completed'], $row);
        app(DoctorScheduleService::class)->save($this->actor, $this->doctor, $data, $block->id);
        app(DoctorScheduleService::class)->delete($this->actor, $this->doctor, $block->id);
        $this->assertNull($block->fresh());
        $this->assertSame('completed', $row->fresh()->status);
    }

    public function test_audit_failure_rolls_back_booking_and_pending_payment(): void
    {
        AuditLog::creating(fn () => throw new \RuntimeException('Synthetic audit failure'));
        try {
            $this->post(route('appointments.store'), $this->payload())->assertSessionHasErrors('appointment');
            $this->assertDatabaseCount('appointments', 0);
            $this->assertDatabaseCount('payments', 0);
        } finally {
            AuditLog::flushEventListeners();
        }
    }

    public function test_partial_agenda_summaries_and_filters_do_not_reveal_foreign_appointments(): void
    {
        $own = $this->booking->save($this->actor, $this->payload());
        $other = $this->booking->save($this->actor, $this->payload(['branch_id' => $this->north->id, 'start_time' => '10:00']));
        $own->payment->update(['payment_status' => 'paid', 'payment_date' => '2026-11-02 10:00:00', 'amount' => 40]);
        $other->payment->update(['payment_status' => 'paid', 'payment_date' => '2026-11-02 10:00:00', 'amount' => 999]);
        $this->actor->branches()->detach($this->north);
        $this->get(route('daily-agenda.index', ['date' => '2026-11-02']))->assertOk()
            ->assertViewHas('summary', fn ($summary) => $summary['total'] === 1 && (float) $summary['income'] === 40.0);
    }

    public function test_listing_filter_ids_and_dates_reject_structures_without_exceptions(): void
    {
        foreach (['appointments.index', 'daily-agenda.index'] as $route) {
            foreach (['doctor_id', 'date', 'search'] as $field) {
                $this->json('GET', route($route), [$field => ['nested' => ['id' => 1]]])
                    ->assertSessionHasErrors($field);
            }
        }
    }

    public function test_legacy_second_precision_is_preserved_and_still_blocks_overlapping_slots(): void
    {
        $row = $this->legacy(['start_time' => '09:00:30', 'end_time' => '09:30:30', 'service_id' => null]);
        $this->assertNotContains('09:30', $this->slots()['available_slots']);
        $this->put(route('appointments.update', $row), ['notes' => 'Administrative'])->assertSessionHasNoErrors();
        $this->assertSame('09:00:30', $row->fresh()->start_time);
        $this->assertSame('09:30:30', $row->fresh()->end_time);
        $this->assertNull($row->fresh()->branch_id);
    }
}
