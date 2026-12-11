<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\User;
use App\Services\ClinicAccessResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClinicAccessResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_permission_is_resolved_from_current_clinic_membership_role(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'users.view', 'guard_name' => 'web']);
        $roleWithPermission = Role::firstOrCreate(['name' => 'resolver-clinic-view', 'guard_name' => 'web']);
        $roleWithPermission->syncPermissions([$permission]);
        $roleWithoutPermission = Role::firstOrCreate(['name' => 'resolver-clinic-none', 'guard_name' => 'web']);
        $globalRole = Role::firstOrCreate(['name' => 'resolver-global-role', 'guard_name' => 'web']);
        $user = User::factory()->create(['status' => 'active']);
        $clinicA = Clinic::factory()->create(['status' => 'active']);
        $clinicB = Clinic::factory()->create(['status' => 'active']);
        $user->assignRole($globalRole);
        $user->clinics()->attach($clinicA->id, ['role_id' => $roleWithPermission->id, 'membership_status' => 'active']);
        $user->clinics()->attach($clinicB->id, ['role_id' => $roleWithoutPermission->id, 'membership_status' => 'active']);
        $resolver = new ClinicAccessResolver;

        $user->forceFill(['current_clinic_id' => $clinicA->id])->save();
        $this->assertTrue($resolver->allows($user->fresh(), 'users.view'));

        $user->forceFill(['current_clinic_id' => $clinicB->id])->save();
        $this->assertFalse($resolver->allows($user->fresh(), 'users.view'));
    }

    public function test_inactive_or_pending_membership_never_authorizes(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'users.view', 'guard_name' => 'web']);
        $role = Role::firstOrCreate(['name' => 'resolver-membership-view', 'guard_name' => 'web']);
        $role->syncPermissions([$permission]);
        $user = User::factory()->create(['status' => 'active']);
        $resolver = new ClinicAccessResolver;

        foreach (['inactive', 'pending'] as $status) {
            $clinic = Clinic::factory()->create(['status' => 'active']);
            $user->clinics()->attach($clinic->id, ['role_id' => $role->id, 'membership_status' => $status]);
            $user->forceFill(['current_clinic_id' => $clinic->id])->save();

            $this->assertNull($resolver->resolve($user->fresh()));
            $this->assertFalse($resolver->allows($user->fresh(), 'users.view'));
        }
    }

    public function test_invalid_current_clinic_context_falls_back_to_a_valid_membership(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'users.view', 'guard_name' => 'web']);
        $role = Role::firstOrCreate(['name' => 'resolver-valid-view', 'guard_name' => 'web']);
        $role->syncPermissions([$permission]);
        $user = User::factory()->create(['status' => 'active']);
        $clinicA = Clinic::factory()->create(['status' => 'active']);
        $clinicB = Clinic::factory()->create(['status' => 'active']);
        $user->clinics()->attach($clinicA->id, ['role_id' => $role->id, 'membership_status' => 'active']);
        $user->forceFill(['current_clinic_id' => $clinicB->id])->save();
        $resolver = new ClinicAccessResolver;

        $membership = $resolver->resolve($user->fresh());
        $this->assertNotNull($membership);
        $this->assertSame($clinicA->id, $membership->clinic_id);
        $this->assertTrue($resolver->allows($user->fresh(), 'users.view'));
        $this->assertSame($clinicA->id, $user->refresh()->current_clinic_id);
    }
}
