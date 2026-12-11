<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Service;
use App\Models\User;
use App\Services\DoctorScheduleService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DoctorScheduleTest extends TestCase
{
    use RefreshDatabase;

    private Clinic $clinic;

    private Doctor $doctor;

    private Branch $branch;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clinic = Clinic::factory()->create();
        $this->branch = $this->clinic->primaryBranch()->sole();
        $this->doctor = Doctor::factory()->for($this->clinic)->withBranches([$this->branch])->create();
        $this->actor = User::factory()->create(['clinic_id' => $this->clinic->id, 'current_clinic_id' => $this->clinic->id]);
        $this->actor->assignRole('administrador');
        $this->actor->clinics()->updateExistingPivot($this->clinic->id, ['role_id' => Role::findByName('administrador')->id, 'membership_status' => 'active']);
        $this->actor->branches()->attach($this->branch->id, ['clinic_id' => $this->clinic->id]);
        $this->actingAs($this->actor);
    }

    private function payload(array $values = []): array
    {
        return array_merge(['branch_id' => $this->branch->id, 'weekday' => 1, 'start_time' => '08:00', 'end_time' => '12:00', 'status' => 'active'], $values);
    }

    private function createBlock(array $values = []): DoctorSchedule
    {
        return app(DoctorScheduleService::class)->save($this->actor, $this->doctor, $this->payload($values));
    }

    private function url(string $action, ?DoctorSchedule $schedule = null): string
    {
        return route('doctors.schedules.'.$action, $schedule ? [$this->doctor, $schedule->id] : $this->doctor);
    }

    public function test_create_blocks_adjacency_and_independent_weekday_branch_doctor(): void
    {
        $this->post($this->url('store'), $this->payload())->assertSessionHasNoErrors()->assertRedirect($this->url('index'));
        $this->createBlock(['start_time' => '12:00', 'end_time' => '14:00']);
        $this->createBlock(['start_time' => '15:00', 'end_time' => '18:00']);
        $this->createBlock(['weekday' => 2]);
        $north = Branch::factory()->for($this->clinic)->create();
        $this->actor->branches()->attach($north->id, ['clinic_id' => $this->clinic->id]);
        $this->doctor->branches()->attach($north->id, ['clinic_id' => $this->clinic->id]);
        $this->createBlock(['branch_id' => $north->id]);
        $other = Doctor::factory()->for($this->clinic)->withBranches([$this->branch])->create();
        $this->post(route('doctors.schedules.store', $other), $this->payload())->assertSessionHasNoErrors();
        $this->assertDatabaseCount('doctor_schedules', 6);
        $this->get($this->url('index'))->assertOk()->assertSee('Lunes')->assertSee('15:00')->assertSee('Agregar horario');
        $this->assertDatabaseHas('audit_logs', ['action' => 'doctor_schedule.created', 'clinic_id' => $this->clinic->id]);
    }

    public static function overlaps(): array
    {
        return [['11:30', '15:00'], ['08:00', '12:00'], ['07:00', '13:00'], ['08:00', '10:00'], ['10:00', '11:00']];
    }

    #[DataProvider('overlaps')]
    public function test_active_overlap_is_rejected_on_create_and_update(string $start, string $end): void
    {
        $this->createBlock();
        $values = $this->payload(['start_time' => $start, 'end_time' => $end]);
        $this->post($this->url('store'), $values)->assertSessionHasErrors('start_time');
        $other = $this->createBlock(['start_time' => '14:00', 'end_time' => '18:00']);
        $this->put($this->url('update', $other), $values)->assertSessionHasErrors('start_time');
        $this->assertSame('14:00:00', $other->fresh()->start_time);
        $this->assertDatabaseCount('doctor_schedules', 2);
    }

    public static function invalidPayloads(): array
    {
        return [
            'equal' => [['end_time' => '08:00'], 'end_time'],
            'reverse' => [['start_time' => '18:00', 'end_time' => '10:00'], 'end_time'],
            'overnight' => [['start_time' => '22:00', 'end_time' => '02:00'], 'end_time'],
            'weekday zero' => [['weekday' => 0], 'weekday'],
            'weekday eight' => [['weekday' => 8], 'weekday'],
            'weekday fraction' => [['weekday' => 1.5], 'weekday'],
            'weekday array' => [['weekday' => []], 'weekday'],
            'start array' => [['start_time' => ['08:00']], 'start_time'],
            'end object' => [['end_time' => (object) []], 'end_time'],
            'status nested' => [['status' => ['x' => ['active']]], 'status'],
            'branch nested' => [['branch_id' => ['id' => 1]], 'branch_id'],
            'invalid time' => [['start_time' => '25:00'], 'start_time'],
            'seconds' => [['start_time' => '08:00:01'], 'start_time'],
            'forged clinic' => [['clinic_id' => 987], 'clinic_id'],
            'forged doctor' => [['doctor_id' => 987], 'doctor_id'],
        ];
    }

    #[DataProvider('invalidPayloads')]
    public function test_malformed_create_and_update_are_controlled_and_do_not_persist(array $values, string $field): void
    {
        $this->postJson($this->url('store'), $this->payload($values))->assertRedirect()->assertSessionHasErrors($field);
        $this->assertDatabaseCount('doctor_schedules', 0);
        $block = $this->createBlock();
        $before = $block->fresh()->getRawOriginal();
        $this->putJson($this->url('update', $block), $this->payload($values))->assertRedirect()->assertSessionHasErrors($field);
        $this->assertSame($before, $block->fresh()->getRawOriginal());
        $this->get($this->url('edit', $block))->assertOk();
    }

    public function test_inactive_overlap_activation_update_self_and_delete_lifecycle(): void
    {
        $active = $this->createBlock();
        $inactive = $this->createBlock(['status' => 'inactive']);
        $this->put($this->url('update', $inactive), $this->payload())->assertSessionHasErrors('start_time');
        $this->put($this->url('update', $active), $this->payload())->assertSessionHasNoErrors();
        $this->delete($this->url('destroy', $active))->assertSessionHasErrors('status');
        $this->put($this->url('update', $active), $this->payload(['status' => 'inactive']))->assertSessionHasNoErrors();
        $this->put($this->url('update', $inactive), $this->payload())->assertSessionHasNoErrors();
        $this->delete($this->url('destroy', $active))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('doctor_schedules', ['id' => $active->id]);
        foreach (['created', 'updated', 'activated', 'deactivated', 'deleted'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'doctor_schedule.'.$action]);
        }
    }

    public function test_unassigned_cross_clinic_and_out_of_scope_branches_are_rejected(): void
    {
        $unassigned = Branch::factory()->for($this->clinic)->create();
        $this->actor->branches()->attach($unassigned->id, ['clinic_id' => $this->clinic->id]);
        $north = Branch::factory()->for($this->clinic)->create(['name' => 'Restricted North']);
        $this->doctor->branches()->attach($north->id, ['clinic_id' => $this->clinic->id]);
        $foreign = Branch::factory()->create();
        foreach ([$unassigned, $north, $foreign] as $branch) {
            $this->post($this->url('store'), $this->payload(['branch_id' => $branch->id]))->assertSessionHasErrors('branch_id');
        }
        $outside = DoctorSchedule::factory()->forAssignment($this->doctor, $north)->create();
        $snapshot = $outside->fresh()->getRawOriginal();
        $this->get($this->url('index'))->assertOk()->assertDontSee('Restricted North');
        $this->get($this->url('edit', $outside))->assertNotFound();
        $this->put($this->url('update', $outside), $this->payload(['status' => 'inactive']))->assertNotFound();
        $this->delete($this->url('destroy', $outside))->assertNotFound();
        $this->assertSame($snapshot, $outside->fresh()->getRawOriginal());
        $this->createBlock();
        $this->assertDatabaseCount('doctor_schedules', 2);
    }

    public function test_foreign_doctors_and_mismatched_schedule_doctor_are_hidden(): void
    {
        $foreign = Doctor::factory()->create();
        $this->post(route('doctors.schedules.store', $foreign), $this->payload())->assertNotFound();
        $this->get(route('doctors.schedules.index', $foreign))->assertNotFound();
        $other = Doctor::factory()->for($this->clinic)->withBranches([$this->branch])->create();
        $block = DoctorSchedule::factory()->forAssignment($other, $this->branch)->create();
        $this->get($this->url('edit', $block))->assertNotFound();
        $this->put($this->url('update', $block), $this->payload())->assertNotFound();
        $this->delete($this->url('destroy', $block))->assertNotFound();
    }

    public static function inactiveEntities(): array
    {
        return [['doctor'], ['branch']];
    }

    #[DataProvider('inactiveEntities')]
    public function test_inactive_entities_preserve_history_but_cannot_create_or_activate(string $entity): void
    {
        $block = $this->createBlock();
        $this->{$entity}->update(['status' => 'inactive']);
        $this->post($this->url('store'), $this->payload(['weekday' => 2]))->assertSessionHasErrors('status');
        $this->post($this->url('store'), $this->payload(['weekday' => 2, 'status' => 'inactive']))->assertSessionHasErrors('status');
        $this->put($this->url('update', $block), $this->payload(['status' => 'inactive']))->assertSessionHasNoErrors();
        $this->put($this->url('update', $block), $this->payload())->assertSessionHasErrors('status');
        $this->assertSame('inactive', $block->fresh()->status);
        $this->assertCount(0, app(DoctorScheduleService::class)->operationalSchedules($this->actor, $this->clinic, $this->doctor, $this->branch, 1));
    }

    public function test_reads_and_writes_preserve_account_access_identity_and_assignments(): void
    {
        $snapshot = $this->actor->fresh()->getRawOriginal();
        $branches = DB::table('branch_user')->get()->toJson();
        $memberships = DB::table('clinic_user')->get()->toJson();
        $assignments = DB::table('doctor_branch')->get()->toJson();
        $block = $this->createBlock(['password' => 'ignored', 'role_id' => 999, 'two_factor_secret' => 'ignored']);
        $this->assertSame($snapshot, $this->actor->fresh()->getRawOriginal());
        $this->assertSame($branches, DB::table('branch_user')->get()->toJson());
        $this->assertSame($memberships, DB::table('clinic_user')->get()->toJson());
        $this->assertSame($assignments, DB::table('doctor_branch')->get()->toJson());
        $writes = [];
        DB::listen(function (QueryExecuted $q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        $service = app(DoctorScheduleService::class);
        $this->assertSame([$block->id], $service->operationalSchedules($this->actor, $this->clinic, $this->doctor, $this->branch, 1)->modelKeys());
        $this->assertCount(0, $service->operationalSchedules($this->actor, $this->clinic, $this->doctor, $this->branch, 2));
        $this->get($this->url('index'))->assertOk();
        $this->get($this->url('edit', $block))->assertOk();
        $this->assertSame([], $writes);
    }

    public function test_active_schedules_block_detach_and_doctor_deletion_without_partial_persistence(): void
    {
        $block = $this->createBlock();
        $name = $this->doctor->name;
        $this->put(route('doctors.update', $this->doctor), ['name' => 'Must roll back', 'consultation_fee' => 40, 'status' => 'active', 'branch_selection' => '1'])
            ->assertSessionHasErrors('branch_ids');
        $this->assertSame($name, $this->doctor->fresh()->name);
        $this->assertCount(1, $this->doctor->branches);
        $this->deleteJson(route('doctors.destroy', $this->doctor))->assertStatus(409)->assertJsonPath('code', 'DOCTOR_HAS_SCHEDULES');
        $this->assertSame('active', $block->fresh()->status);
    }

    public function test_database_requires_same_clinic_doctor_and_branch_witnesses(): void
    {
        $foreign = Branch::factory()->create();
        foreach ([[$foreign->id, $this->clinic->id], [$foreign->id, $foreign->clinic_id], [$this->branch->id, $foreign->clinic_id]] as [$branch, $clinic]) {
            try {
                DB::table('doctor_schedules')->insert(['doctor_id' => $this->doctor->id, 'branch_id' => $branch, 'clinic_id' => $clinic, 'weekday' => 1, 'start_time' => '08:00', 'end_time' => '12:00', 'status' => 'active']);
                $this->fail('Invalid witness was accepted');
            } catch (QueryException) {
                $this->assertDatabaseCount('doctor_schedules', 0);
            }
        }
    }

    public function test_zero_configuration_factory_and_services_are_independent_of_login(): void
    {
        $this->assertNull($this->doctor->user_id);
        $this->assertDatabaseCount('doctor_schedules', 0);
        $this->get($this->url('index'))->assertOk()->assertSee('Horario aún no configurado');
        $service = Service::factory()->for($this->clinic)->create();
        $this->doctor->services()->attach($service);
        $users = User::count();
        $doctors = Doctor::count();
        $access = DB::table('branch_user')->count();
        DoctorSchedule::factory()->forAssignment($this->doctor, $this->branch)->create();
        $this->assertSame($users, User::count());
        $this->assertSame($doctors, Doctor::count());
        $this->assertSame($access, DB::table('branch_user')->count());
        $this->assertSame($service->id, $this->doctor->services()->sole()->id);
        $this->assertTrue(Schema::hasColumn('appointments', 'branch_id'));
        $this->assertDatabaseCount('service_branch', 0);
        $this->assertFalse(Schema::hasTable('doctor_schedule_exceptions'));
    }

    public function test_direct_service_revalidates_malformed_data_and_stale_access(): void
    {
        try {
            $this->createBlock(['start_time' => ['08:00']]);
            $this->fail('Malformed service payload accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('start_time', $e->errors());
        }
        $this->actor->branches()->detach($this->branch);
        $this->post($this->url('store'), $this->payload())->assertNotFound();
        $this->assertDatabaseCount('doctor_schedules', 0);
    }

    public function test_platform_owner_and_non_editor_have_no_implicit_mutation_access(): void
    {
        $owner = User::factory()->create(['clinic_id' => null, 'current_clinic_id' => null]);
        $owner->assignRole('super_admin');
        $this->actingAs($owner)->post($this->url('store'), $this->payload())->assertForbidden();
        $this->actor->clinics()->updateExistingPivot($this->clinic->id, ['role_id' => Role::findByName('medico')->id]);
        $this->actingAs($this->actor)->post($this->url('store'), $this->payload())->assertForbidden();
        $this->assertDatabaseCount('doctor_schedules', 0);
    }

    public function test_oversized_and_non_numeric_schedule_route_ids_return_404(): void
    {
        foreach (['99999999999999999999999999999', 'array', '1.5'] as $id) {
            $this->get(route('doctors.schedules.edit', [$this->doctor, $id]))->assertNotFound();
            $this->put(route('doctors.schedules.update', [$this->doctor, $id]), $this->payload())->assertNotFound();
            $this->delete(route('doctors.schedules.destroy', [$this->doctor, $id]))->assertNotFound();
        }
    }

    public static function invalidContexts(): array
    {
        return [['inactive'], ['pending'], ['clinic'], ['user']];
    }

    #[DataProvider('invalidContexts')]
    public function test_inactive_or_pending_context_cannot_write(string $context): void
    {
        if ($context === 'clinic') {
            $this->clinic->update(['status' => 'inactive']);
        } elseif ($context === 'user') {
            $this->actor->update(['status' => 'inactive']);
        } else {
            $this->actor->clinics()->updateExistingPivot($this->clinic->id, ['membership_status' => $context]);
        }
        $response = $this->postJson($this->url('store'), $this->payload());
        $this->assertContains($response->status(), [302, 403]);
        $this->assertDatabaseCount('doctor_schedules', 0);
    }

    public function test_schedule_routes_require_auth_verification_and_mfa(): void
    {
        auth()->logout();
        $this->get($this->url('index'))->assertRedirect(route('login'));
        $this->actor->forceFill(['email_verified_at' => null])->saveQuietly();
        $this->actingAs($this->actor)->get($this->url('index'))->assertRedirect(route('verification.notice'));
        $this->actor->forceFill(['email_verified_at' => now()])->saveQuietly();
        $this->flushSession();
        $this->actingAsWithoutMfaVerification($this->actor)->get($this->url('index'))->assertRedirect();
        $this->assertDatabaseCount('doctor_schedules', 0);
    }

    public function test_explicit_cleanup_allows_detach_and_factory_rejects_invalid_assignment(): void
    {
        $block = $this->createBlock(['status' => 'inactive']);
        $this->delete($this->url('destroy', $block))->assertSessionHasNoErrors();
        $this->put(route('doctors.update', $this->doctor), ['name' => $this->doctor->name, 'consultation_fee' => 40, 'status' => 'active', 'branch_selection' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertCount(0, $this->doctor->branches()->get());
        $this->expectException(\InvalidArgumentException::class);
        DoctorSchedule::factory()->forAssignment($this->doctor, $this->branch)->create();
    }

    public function test_clinic_switch_does_not_mix_schedules(): void
    {
        $block = $this->createBlock();
        $other = Clinic::factory()->create();
        $this->actor->clinics()->attach($other->id, ['role_id' => Role::findByName('administrador')->id, 'membership_status' => 'active']);
        $this->post(route('switch-clinic', $other))->assertRedirect();
        $this->get($this->url('index'))->assertNotFound();
        $this->put($this->url('update', $block), $this->payload())->assertNotFound();
        $this->assertDatabaseHas('doctor_schedules', ['id' => $block->id, 'clinic_id' => $this->clinic->id]);
    }

    private function doctorPayload(array $values = []): array
    {
        return array_merge(['name' => $this->doctor->name, 'consultation_fee' => $this->doctor->consultation_fee,
            'status' => $this->doctor->fresh()->status, 'branch_selection' => '1'], $values);
    }

    public function test_inactive_schedule_survives_detach_and_requires_reassignment_before_edit_or_activation(): void
    {
        $block = $this->createBlock(['status' => 'inactive']);
        $before = $block->fresh()->getRawOriginal();
        $account = $this->actor->fresh()->getRawOriginal();
        $access = DB::table('branch_user')->get()->toJson();
        $membership = DB::table('clinic_user')->get()->toJson();
        $this->put(route('doctors.update', $this->doctor), $this->doctorPayload())->assertSessionHasNoErrors();
        $this->assertCount(0, $this->doctor->branches()->get());
        $this->assertSame($before, $block->fresh()->getRawOriginal());
        $this->assertSame($account, $this->actor->fresh()->getRawOriginal());
        $this->assertSame($access, DB::table('branch_user')->get()->toJson());
        $this->assertSame($membership, DB::table('clinic_user')->get()->toJson());
        $this->get($this->url('index'))->assertOk()->assertSee('Histórico:')->assertDontSee('Agregar horario');
        $this->get($this->url('edit', $block))->assertOk()->assertSee('Horario histórico')->assertDontSee('Guardar cambios');
        $this->post($this->url('store'), $this->payload())->assertSessionHasErrors('branch_id');
        $this->put($this->url('update', $block), $this->payload())->assertSessionHasErrors('branch_id');
        $this->put($this->url('update', $block), $this->payload(['status' => 'inactive', 'weekday' => 2]))->assertSessionHasErrors('branch_id');
        $this->assertSame($before, $block->fresh()->getRawOriginal());
        $this->put(route('doctors.update', $this->doctor), $this->doctorPayload(['branch_ids' => [$this->branch->id]]))
            ->assertSessionHasNoErrors();
        $overlap = $this->createBlock();
        $this->put($this->url('update', $block), $this->payload())->assertSessionHasErrors('start_time');
        $this->put($this->url('update', $overlap), $this->payload(['status' => 'inactive']))->assertSessionHasNoErrors();
        $this->put($this->url('update', $block), $this->payload())->assertSessionHasNoErrors();
        $this->assertSame('active', $block->fresh()->status);
    }

    public function test_partial_actor_detaches_only_own_inactive_branch_and_can_clean_up_its_history(): void
    {
        $north = Branch::factory()->for($this->clinic)->create(['name' => 'Restricted North']);
        $this->doctor->branches()->attach($north->id, ['clinic_id' => $this->clinic->id]);
        $outside = DoctorSchedule::factory()->forAssignment($this->doctor, $north)->create();
        $outsideSnapshot = $outside->fresh()->getRawOriginal();
        $northAssignment = DB::table('doctor_branch')->where('doctor_id', $this->doctor->id)->where('branch_id', $north->id)->first();
        $block = $this->createBlock();
        $this->put(route('doctors.update', $this->doctor), $this->doctorPayload())->assertSessionHasErrors('branch_ids');
        $this->put($this->url('update', $block), $this->payload(['status' => 'inactive']))->assertSessionHasNoErrors();
        $before = $block->fresh()->getRawOriginal();
        $account = $this->actor->fresh()->getRawOriginal();
        $access = DB::table('branch_user')->get()->toJson();
        $membership = DB::table('clinic_user')->get()->toJson();
        $this->followingRedirects()->put(route('doctors.update', $this->doctor), $this->doctorPayload())->assertOk();
        $this->assertSame([$north->id], $this->doctor->branches()->pluck('branches.id')->all());
        $this->assertSame($before, $block->fresh()->getRawOriginal());
        $this->assertSame($outsideSnapshot, $outside->fresh()->getRawOriginal());
        $this->assertEquals($northAssignment, DB::table('doctor_branch')->where('doctor_id', $this->doctor->id)->where('branch_id', $north->id)->first());
        $this->assertSame($account, $this->actor->fresh()->getRawOriginal());
        $this->assertSame($access, DB::table('branch_user')->get()->toJson());
        $this->assertSame($membership, DB::table('clinic_user')->get()->toJson());
        $this->get(route('doctors.show', $this->doctor))->assertForbidden();
        $this->get($this->url('index'))->assertOk()->assertSee('Histórico:')->assertDontSee('Restricted North');
        $this->get($this->url('edit', $block))->assertOk()->assertSee('Horario histórico');
        $this->get($this->url('edit', $outside))->assertNotFound();
        $this->put($this->url('update', $outside), $this->payload(['status' => 'inactive']))->assertNotFound();
        $this->delete($this->url('destroy', $outside))->assertNotFound();
        $this->followingRedirects()->delete($this->url('destroy', $block))->assertOk();
        $this->assertDatabaseMissing('doctor_schedules', ['id' => $block->id]);
        $this->assertSame($outsideSnapshot, $outside->fresh()->getRawOriginal());
        $this->assertSame([$north->id], $this->doctor->branches()->pluck('branches.id')->all());
        $this->get($this->url('index'))->assertNotFound();
    }

    public function test_historical_operational_reads_are_read_only_even_if_status_was_changed_outside_service(): void
    {
        $block = $this->createBlock(['status' => 'inactive']);
        $this->put(route('doctors.update', $this->doctor), $this->doctorPayload())->assertSessionHasNoErrors();
        $service = app(DoctorScheduleService::class);
        $this->assertCount(0, $service->operationalSchedules($this->actor, $this->clinic, $this->doctor, $this->branch, 1));
        DB::table('doctor_schedules')->where('id', $block->id)->update(['status' => 'active']);
        $writes = [];
        DB::listen(function (QueryExecuted $q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        $this->assertCount(0, $service->operationalSchedules($this->actor, $this->clinic, $this->doctor, $this->branch, 1));
        $this->get($this->url('index'))->assertOk();
        $this->get($this->url('edit', $block))->assertOk();
        $this->assertSame([], $writes);
    }

    #[DataProvider('inactiveEntities')]
    public function test_inactive_parent_does_not_change_schedule_status_or_erase_detached_history(string $entity): void
    {
        $block = $this->createBlock();
        $this->{$entity}->update(['status' => 'inactive']);
        $this->assertSame('active', $block->fresh()->status);
        // Doctor Domain keeps inactive Branch assignments on form sync; restore Branch
        // before requesting detach. Parent inactivity must never stand in for deactivation.
        if ($entity === 'branch') {
            $this->branch->update(['status' => 'active']);
        }
        $this->put(route('doctors.update', $this->doctor), $this->doctorPayload())->assertSessionHasErrors('branch_ids');
        $this->put($this->url('update', $block), $this->payload(['status' => 'inactive']))->assertSessionHasNoErrors();
        $this->put(route('doctors.update', $this->doctor), $this->doctorPayload())->assertSessionHasNoErrors();
        $this->{$entity}->update(['status' => 'inactive']);
        $this->assertSame('inactive', $block->fresh()->status);
        $this->put($this->url('update', $block), $this->payload())->assertSessionHasErrors('branch_id');
        $this->assertCount(0, app(DoctorScheduleService::class)->operationalSchedules($this->actor, $this->clinic, $this->doctor, $this->branch, 1));
        $this->delete($this->url('destroy', $block))->assertSessionHasNoErrors();
    }

    public function test_history_blocks_doctor_delete_without_erasing_services_or_schedules(): void
    {
        $block = $this->createBlock(['status' => 'inactive']);
        $service = Service::factory()->for($this->clinic)->create();
        $this->doctor->services()->attach($service);
        $this->put(route('doctors.update', $this->doctor), $this->doctorPayload())->assertSessionHasNoErrors();
        $this->deleteJson(route('doctors.destroy', $this->doctor))->assertStatus(409)
            ->assertJsonPath('code', 'DOCTOR_HAS_SCHEDULES');
        $this->delete(route('doctors.destroy', $this->doctor))->assertSessionHas('error', fn ($message) => str_contains($message, 'históricos'));
        $this->assertDatabaseHas('doctor_schedules', ['id' => $block->id]);
        $this->assertSame($service->id, $this->doctor->services()->sole()->id);
        $this->delete($this->url('destroy', $block))->assertSessionHasNoErrors();
        $this->deleteJson(route('doctors.destroy', $this->doctor))->assertOk();
        $this->assertDatabaseMissing('doctors', ['id' => $this->doctor->id]);
    }

    public function test_historical_access_does_not_bypass_branch_revocation_or_clinic_scope(): void
    {
        $block = $this->createBlock(['status' => 'inactive']);
        $this->put(route('doctors.update', $this->doctor), $this->doctorPayload())->assertSessionHasNoErrors();
        $this->actor->branches()->detach($this->branch);
        $this->get($this->url('edit', $block))->assertNotFound();
        $this->put($this->url('update', $block), $this->payload())->assertNotFound();
        $this->delete($this->url('destroy', $block))->assertNotFound();
        $this->assertDatabaseHas('doctor_schedules', ['id' => $block->id]);
        $foreign = Doctor::factory()->create();
        $this->get(route('doctors.schedules.edit', [$foreign, $block->id]))->assertNotFound();
    }
}
