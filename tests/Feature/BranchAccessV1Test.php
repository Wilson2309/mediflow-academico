<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Clinic;
use App\Models\User;
use App\Services\BranchAccessProvisioner;
use App\Services\BranchAccessResolver;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class BranchAccessV1Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $administrator = Role::findOrCreate('administrador', 'web');
        $permissions = collect(['users.view', 'users.update', 'users.create'])
            ->map(fn (string $name) => Permission::findOrCreate($name, 'web'));
        $administrator->syncPermissions($permissions);
        Role::findOrCreate('recepcionista', 'web');
        Role::findOrCreate('super_admin', 'web');
    }

    public function test_user_selects_only_an_authorized_active_branch_and_the_choice_is_audited(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->member($clinic);
        $primary = $this->grantPrimary($user, $clinic);
        $secondary = Branch::factory()->for($clinic)->create(['name' => 'Norte']);
        $this->grant($user, $clinic, $secondary);
        $user->forceFill(['current_branch_id' => $primary->id])->saveQuietly();

        $this->actingAs($user)
            ->post(route('switch-branch'), ['branch_id' => $secondary->id])
            ->assertRedirect(route('dashboard'));

        $this->assertSame($secondary->id, $user->refresh()->current_branch_id);
        $this->assertDatabaseHas('audit_logs', [
            'clinic_id' => $clinic->id,
            'user_id' => $user->id,
            'action' => 'branch.context_switched',
            'module' => 'branches',
        ]);
    }

    public function test_switch_rejects_unassigned_foreign_and_inactive_branches_without_enumeration(): void
    {
        $clinic = Clinic::factory()->create();
        $foreignClinic = Clinic::factory()->create();
        $user = $this->member($clinic);
        $primary = $this->grantPrimary($user, $clinic);
        $unassigned = Branch::factory()->for($clinic)->create();
        $foreign = $foreignClinic->primaryBranch()->sole();
        $inactive = Branch::factory()->for($clinic)->inactive()->create();
        $this->grant($user, $clinic, $inactive);
        $user->forceFill(['current_branch_id' => $primary->id])->saveQuietly();

        foreach ([$unassigned, $foreign, $inactive] as $branch) {
            $this->actingAs($user)
                ->post(route('switch-branch'), ['branch_id' => $branch->id])
                ->assertNotFound();
            $this->assertSame($primary->id, $user->refresh()->current_branch_id);
        }

        $this->assertDatabaseMissing('audit_logs', ['action' => 'branch.context_switched']);
    }

    public function test_resolver_is_read_only_and_falls_back_primary_then_deterministically(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->member($clinic);
        $primary = $this->grantPrimary($user, $clinic);
        $north = Branch::factory()->for($clinic)->create(['name' => 'Norte']);
        $south = Branch::factory()->for($clinic)->create(['name' => 'Sur']);
        $this->grant($user, $clinic, $north);
        $this->grant($user, $clinic, $south);
        $resolver = app(BranchAccessResolver::class);

        $user->forceFill(['current_branch_id' => $south->id])->saveQuietly();
        $this->assertSame($south->id, $resolver->resolveCurrentBranch($user->fresh(), $clinic)?->id);

        $this->revoke($user, $primary);
        $this->revoke($user, $south);
        $user->forceFill(['current_branch_id' => $primary->id])->saveQuietly();

        $userUpdates = [];
        DB::listen(function (QueryExecuted $query) use (&$userUpdates): void {
            $sql = strtolower($query->sql);

            if (str_starts_with($sql, 'update')
                && (str_contains($sql, 'update "users"') || str_contains($sql, 'update `users`'))
                && str_contains($sql, 'current_branch_id')) {
                $userUpdates[] = $query->sql;
            }
        });

        $context = $resolver->resolveContext($user->fresh(), $clinic);

        $this->assertSame($north->id, $context['currentBranch']?->id);
        $this->assertSame($primary->id, $user->refresh()->current_branch_id);
        $this->assertSame([], $userUpdates, 'Branch context resolution must not update users.');
    }

    public function test_primary_is_never_a_universal_permission_and_zero_assignments_resolve_null(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->member($clinic);
        $primary = $clinic->primaryBranch()->sole();
        $user->forceFill(['current_branch_id' => $primary->id])->saveQuietly();

        $context = app(BranchAccessResolver::class)->resolveContext($user->fresh(), $clinic);

        $this->assertNull($context['currentBranch']);
        $this->assertCount(0, $context['availableBranches']);
        $this->assertSame($primary->id, $user->refresh()->current_branch_id);
        $this->assertDatabaseHas('clinic_user', [
            'clinic_id' => $clinic->id,
            'user_id' => $user->id,
            'membership_status' => 'active',
        ]);
    }

    public function test_inactive_current_branch_is_ignored_without_writing_during_resolution(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->member($clinic);
        $primary = $this->grantPrimary($user, $clinic);
        $inactive = Branch::factory()->for($clinic)->create();
        $this->grant($user, $clinic, $inactive);
        $user->forceFill(['current_branch_id' => $inactive->id])->saveQuietly();
        $inactive->update(['status' => 'inactive']);

        $this->assertSame($primary->id, app(BranchAccessResolver::class)
            ->resolveCurrentBranch($user->fresh(), $clinic)?->id);
        $this->assertSame($inactive->id, $user->refresh()->current_branch_id);
        $this->assertDatabaseHas('branch_user', [
            'branch_id' => $inactive->id,
            'clinic_id' => $clinic->id,
            'user_id' => $user->id,
        ]);
    }

    public function test_clinic_switch_reconciles_branch_and_never_keeps_the_previous_clinics_branch(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $user = $this->member($clinicA);
        $this->attachMembership($user, $clinicB, 'administrador');
        $branchA = $this->grantPrimary($user, $clinicA);
        $branchB = $this->grantPrimary($user, $clinicB);
        $user->forceFill(['current_branch_id' => $branchA->id])->saveQuietly();

        $this->actingAs($user)->post(route('switch-clinic', $clinicB))->assertRedirect(route('dashboard'));

        $fresh = $user->refresh();
        $this->assertSame($clinicB->id, $fresh->current_clinic_id);
        $this->assertSame($branchB->id, $fresh->current_branch_id);
    }

    public function test_clinic_switch_with_no_authorized_branch_leaves_a_safe_null_context(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $user = $this->member($clinicA);
        $this->attachMembership($user, $clinicB, 'administrador');
        $branchA = $this->grantPrimary($user, $clinicA);
        $user->forceFill(['current_branch_id' => $branchA->id])->saveQuietly();

        $this->actingAs($user)->post(route('switch-clinic', $clinicB))->assertRedirect(route('dashboard'));

        $fresh = $user->refresh();
        $this->assertSame($clinicB->id, $fresh->current_clinic_id);
        $this->assertNull($fresh->current_branch_id);
    }

    public function test_admin_assigns_multiple_branches_without_changing_the_clinic_role(): void
    {
        $clinic = Clinic::factory()->create();
        $admin = $this->member($clinic, 'administrador');
        $target = $this->member($clinic, 'recepcionista');
        $primary = $this->grantPrimary($target, $clinic);
        $secondary = Branch::factory()->for($clinic)->create();
        $this->grant($admin, $clinic, $primary);
        $this->grant($admin, $clinic, $secondary);
        $roleId = $target->memberships()->where('clinic_id', $clinic->id)->value('role_id');

        $this->actingAs($admin)
            ->put(route('users.update', $target), $this->updatePayload([$primary->id, $secondary->id]))
            ->assertRedirect(route('users.show', $target));

        $this->assertDatabaseHas('branch_user', ['branch_id' => $primary->id, 'user_id' => $target->id]);
        $this->assertDatabaseHas('branch_user', ['branch_id' => $secondary->id, 'user_id' => $target->id]);
        $this->assertSame($roleId, $target->memberships()->where('clinic_id', $clinic->id)->value('role_id'));
        $this->assertFalse(Schema::hasColumn('branch_user', 'role_id'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.branch_access_updated']);
    }

    public function test_admin_cannot_assign_cross_clinic_branch_and_existing_access_remains(): void
    {
        $clinic = Clinic::factory()->create();
        $foreignClinic = Clinic::factory()->create();
        $admin = $this->member($clinic, 'administrador');
        $target = $this->member($clinic, 'recepcionista');
        $primary = $this->grantPrimary($target, $clinic);
        $this->grant($admin, $clinic, $primary);

        $this->actingAs($admin)
            ->from(route('users.edit', $target))
            ->put(route('users.update', $target), $this->updatePayload([
                $foreignClinic->primaryBranch()->sole()->id,
            ]))
            ->assertRedirect(route('users.edit', $target))
            ->assertSessionHasErrors('branch_ids.0');

        $this->assertDatabaseHas('branch_user', ['branch_id' => $primary->id, 'user_id' => $target->id]);
        $this->assertDatabaseMissing('branch_user', [
            'branch_id' => $foreignClinic->primaryBranch()->sole()->id,
            'user_id' => $target->id,
        ]);
    }

    public function test_admin_cannot_mutate_branch_access_outside_their_own_branch_scope(): void
    {
        $clinic = Clinic::factory()->create();
        $admin = $this->member($clinic, 'administrador');
        $target = $this->member($clinic, 'recepcionista');
        $primary = $this->grantPrimary($target, $clinic);
        $restricted = Branch::factory()->for($clinic)->create(['name' => 'Restricted Branch']);
        $this->grant($target, $clinic, $restricted);
        $this->grant($admin, $clinic, $primary);

        $this->actingAs($admin)
            ->from(route('users.edit', $target))
            ->put(route('users.update', $target), $this->updatePayload([$restricted->id]))
            ->assertRedirect(route('users.edit', $target))
            ->assertSessionHasErrors('branch_ids.0');

        $this->assertDatabaseHas('branch_user', ['branch_id' => $primary->id, 'user_id' => $target->id]);
        $this->assertDatabaseHas('branch_user', ['branch_id' => $restricted->id, 'user_id' => $target->id]);

        $this->actingAs($admin)->get(route('users.edit', $target))
            ->assertOk()
            ->assertDontSee($restricted->name);

        $this->actingAs($admin)
            ->put(route('users.update', $target), $this->updatePayload([]))
            ->assertRedirect();

        $this->assertDatabaseMissing('branch_user', ['branch_id' => $primary->id, 'user_id' => $target->id]);
        $this->assertDatabaseHas('branch_user', ['branch_id' => $restricted->id, 'user_id' => $target->id]);
    }

    public function test_revoking_current_branch_reconciles_it_and_zero_access_is_supported(): void
    {
        $clinic = Clinic::factory()->create();
        $admin = $this->member($clinic, 'administrador');
        $target = $this->member($clinic, 'recepcionista');
        $primary = $this->grantPrimary($target, $clinic);
        $secondary = Branch::factory()->for($clinic)->create();
        $this->grant($target, $clinic, $secondary);
        $this->grant($admin, $clinic, $primary);
        $this->grant($admin, $clinic, $secondary);
        $target->forceFill(['current_branch_id' => $secondary->id])->saveQuietly();

        $this->actingAs($admin)
            ->put(route('users.update', $target), $this->updatePayload([$primary->id]))
            ->assertRedirect();
        $this->assertSame($primary->id, $target->refresh()->current_branch_id);
        $this->assertDatabaseMissing('branch_user', ['branch_id' => $secondary->id, 'user_id' => $target->id]);

        $this->actingAs($admin)
            ->put(route('users.update', $target), $this->updatePayload([]))
            ->assertRedirect();
        $this->assertNull($target->refresh()->current_branch_id);
        $this->assertDatabaseMissing('branch_user', ['clinic_id' => $clinic->id, 'user_id' => $target->id]);
        $this->assertDatabaseHas('clinic_user', ['clinic_id' => $clinic->id, 'user_id' => $target->id]);
    }

    public function test_inactive_membership_cannot_select_branch_and_clears_current_on_update(): void
    {
        $clinic = Clinic::factory()->create();
        $admin = $this->member($clinic, 'administrador');
        $target = $this->member($clinic, 'recepcionista');
        $primary = $this->grantPrimary($target, $clinic);
        $this->grant($admin, $clinic, $primary);
        $target->forceFill(['current_branch_id' => $primary->id])->saveQuietly();
        $payload = $this->updatePayload([$primary->id], 'inactive');

        $this->actingAs($admin)->put(route('users.update', $target), $payload)->assertRedirect(route('users.index'));

        $this->assertNull($target->refresh()->current_branch_id);
        $this->actingAs($target)
            ->post(route('switch-branch'), ['branch_id' => $primary->id])
            ->assertRedirect(route('login', absolute: false));
    }

    public function test_multiclinic_context_and_available_branches_never_cross_clinic(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $user = $this->member($clinicA);
        $this->attachMembership($user, $clinicB, 'administrador');
        $branchA = $this->grantPrimary($user, $clinicA);
        $branchB = $this->grantPrimary($user, $clinicB);
        $extraA = Branch::factory()->for($clinicA)->create(['name' => 'Visible A']);
        $extraB = Branch::factory()->for($clinicB)->create(['name' => 'Oculta B']);
        $this->grant($user, $clinicA, $extraA);
        $this->grant($user, $clinicB, $extraB);
        $user->forceFill(['current_branch_id' => $branchA->id])->saveQuietly();

        $context = app(BranchAccessResolver::class)->resolveContext($user->fresh(), $clinicA);

        $this->assertSame($branchA->id, $context['currentBranch']?->id);
        $this->assertEqualsCanonicalizing([$branchA->id, $extraA->id], $context['availableBranches']->modelKeys());
        $this->assertNotContains($branchB->id, $context['availableBranches']->modelKeys());
        $this->assertNotContains($extraB->id, $context['availableBranches']->modelKeys());

        $membershipB = $user->memberships()
            ->with(['clinic', 'role.permissions'])
            ->where('clinic_id', $clinicB->id)
            ->sole();
        $foreignContext = app(BranchAccessResolver::class)
            ->resolveContext($user->fresh(), $clinicB, $membershipB);

        $this->assertNull($foreignContext['currentBranch']);
        $this->assertCount(0, $foreignContext['availableBranches']);

        $membershipA = $user->memberships()
            ->with(['clinic', 'role.permissions'])
            ->where('clinic_id', $clinicA->id)
            ->sole();
        $user->forceFill(['status' => 'inactive'])->saveQuietly();
        $inactiveContext = app(BranchAccessResolver::class)
            ->resolveContext($user->fresh(), $clinicA, $membershipA);

        $this->assertNull($inactiveContext['currentBranch']);
        $this->assertCount(0, $inactiveContext['availableBranches']);
    }

    public function test_layout_exposes_organization_and_only_authorized_active_branch_options(): void
    {
        $clinic = Clinic::factory()->create(['name' => 'Organización Uno']);
        $foreignClinic = Clinic::factory()->create();
        $user = $this->member($clinic);
        $current = $this->grantPrimary($user, $clinic);
        $visible = Branch::factory()->for($clinic)->create(['name' => 'Sucursal Visible']);
        $hidden = Branch::factory()->for($clinic)->create(['name' => 'Sucursal No Asignada']);
        $inactive = Branch::factory()->for($clinic)->inactive()->create(['name' => 'Sucursal Inactiva']);
        $foreign = Branch::factory()->for($foreignClinic)->create(['name' => 'Sucursal Extranjera']);
        $this->grant($user, $clinic, $visible);
        $this->grant($user, $clinic, $inactive);
        $user->forceFill(['current_branch_id' => $current->id])->saveQuietly();

        $this->actingAs($user)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Organización activa')
            ->assertSee('Sucursal activa')
            ->assertSee($visible->name)
            ->assertDontSee($hidden->name)
            ->assertDontSee($inactive->name)
            ->assertDontSee($foreign->name);
    }

    public function test_super_admin_has_no_implicit_branch_context(): void
    {
        $clinic = Clinic::factory()->create();
        $owner = User::factory()->create([
            'clinic_id' => null,
            'current_clinic_id' => null,
            'current_branch_id' => null,
        ]);
        $owner->assignRole('super_admin');

        $this->assertNull(app(BranchAccessResolver::class)->resolveCurrentBranch($owner, $clinic));
        $this->assertDatabaseMissing('branch_user', ['user_id' => $owner->id]);
    }

    public function test_switch_endpoint_is_post_only_and_uses_clinical_context_middleware(): void
    {
        $route = Route::getRoutes()->getByName('switch-branch');

        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
        $middleware = $route->gatherMiddleware();
        $this->assertContains('auth', $middleware);
        $this->assertContains('verified', $middleware);
        $this->assertContains('active_clinic', $middleware);
        $this->assertContains('web', $middleware);
        $this->get('/switch-branch')->assertMethodNotAllowed();
    }

    public function test_switch_endpoint_requires_the_global_mfa_context(): void
    {
        $clinic = Clinic::factory()->create();
        $user = $this->member($clinic);
        $current = $this->grantPrimary($user, $clinic);
        $alternative = Branch::factory()->for($clinic)->create();
        $this->grant($user, $clinic, $alternative);
        $user->forceFill(['current_branch_id' => $current->id])->saveQuietly();

        $this->actingAsWithoutMfaVerification($user)
            ->post(route('switch-branch'), ['branch_id' => $alternative->id])
            ->assertRedirect(route('profile.mfa.show'));

        $this->assertSame($current->id, $user->refresh()->current_branch_id);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'branch.context_switched',
        ]);
    }

    public function test_schema_is_additive_and_keeps_branch_access_separate_from_roles(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'current_branch_id'));
        $this->assertFalse(Schema::hasColumn('branch_user', 'role_id'));
        $this->assertFalse(Schema::hasColumn('branch_user', 'permissions'));
        $this->assertFalse(Schema::hasColumn('branch_user', 'membership_status'));
    }

    private function member(Clinic $clinic, string $roleName = 'administrador'): User
    {
        $user = User::factory()->create([
            'clinic_id' => $clinic->id,
            'current_clinic_id' => $clinic->id,
            'current_branch_id' => null,
        ]);
        $user->assignRole($roleName);
        $this->attachMembership($user, $clinic, $roleName);

        return $user;
    }

    private function attachMembership(User $user, Clinic $clinic, string $roleName, string $status = 'active'): void
    {
        $role = Role::findOrCreate($roleName, 'web');
        $user->clinics()->syncWithoutDetaching([
            $clinic->id => [
                'role_id' => $role->id,
                'membership_status' => $status,
            ],
        ]);
    }

    private function grantPrimary(User $user, Clinic $clinic): Branch
    {
        return app(BranchAccessProvisioner::class)->grantPrimaryAccess($user, $clinic);
    }

    private function grant(User $user, Clinic $clinic, Branch $branch): void
    {
        DB::table('branch_user')->insert([
            'branch_id' => $branch->id,
            'clinic_id' => $clinic->id,
            'user_id' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function revoke(User $user, Branch $branch): void
    {
        DB::table('branch_user')
            ->where('branch_id', $branch->id)
            ->where('user_id', $user->id)
            ->delete();
    }

    /** @param array<int, int> $branchIds */
    private function updatePayload(array $branchIds, string $membershipStatus = 'active'): array
    {
        return [
            'role' => 'recepcionista',
            'membership_status' => $membershipStatus,
            'specialty_id' => null,
            'license_number' => null,
            'doctor_phone' => null,
            'consultation_fee' => null,
            'doctor_status' => null,
            'branch_assignments_present' => '1',
            'branch_ids' => $branchIds,
        ];
    }
}
