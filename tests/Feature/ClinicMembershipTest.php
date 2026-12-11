<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\ClinicMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClinicMembershipTest extends TestCase
{
    use RefreshDatabase;
    public function test_same_user_can_have_different_membership_roles_in_different_clinics(): void
    {
        $user = User::factory()->create();
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();
        $administrator = Role::firstOrCreate(['name' => 'administrador', 'guard_name' => 'web']);
        $receptionist = Role::firstOrCreate(['name' => 'recepcionista', 'guard_name' => 'web']);

        $user->clinics()->attach($clinicA->id, ['role_id' => $administrator->id]);
        $user->clinics()->attach($clinicB->id, ['role_id' => $receptionist->id]);

        $membershipA = ClinicMembership::query()
            ->where('user_id', $user->id)
            ->where('clinic_id', $clinicA->id)
            ->firstOrFail();
        $membershipB = ClinicMembership::query()
            ->where('user_id', $user->id)
            ->where('clinic_id', $clinicB->id)
            ->firstOrFail();

        $this->assertSame($administrator->id, $membershipA->role_id);
        $this->assertSame($receptionist->id, $membershipB->role_id);
    }

    public function test_membership_status_is_independent_for_each_clinic(): void
    {
        $user = User::factory()->create();
        $clinicA = Clinic::factory()->create(['status' => 'active']);
        $clinicB = Clinic::factory()->create(['status' => 'active']);

        $user->clinics()->attach($clinicA->id, ['membership_status' => 'active']);
        $user->clinics()->attach($clinicB->id, ['membership_status' => 'inactive']);

        $membershipA = ClinicMembership::query()
            ->where('user_id', $user->id)
            ->where('clinic_id', $clinicA->id)
            ->firstOrFail();
        $membershipB = ClinicMembership::query()
            ->where('user_id', $user->id)
            ->where('clinic_id', $clinicB->id)
            ->firstOrFail();

        $this->assertSame('active', $membershipA->membership_status);
        $this->assertSame('inactive', $membershipB->membership_status);
        $this->assertTrue($membershipA->isActive());
        $this->assertTrue($membershipB->isInactive());
    }
}
