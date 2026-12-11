<?php

namespace Tests\Unit;

use App\Models\Clinic;
use App\Models\User;
use App\Support\Identity\MfaPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MfaPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_requires_mfa(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        $this->assertTrue($this->policy()->requiresMfa($user));
    }

    public function test_each_active_clinical_membership_role_requires_mfa(): void
    {
        foreach (['administrador', 'medico', 'recepcionista', 'caja_finanzas'] as $roleName) {
            $user = User::factory()->create();
            $clinic = Clinic::factory()->create(['status' => 'active']);
            $this->attach($user, $clinic, Role::findOrCreate($roleName, 'web'));

            $this->assertTrue($this->policy()->requiresMfa($user), $roleName);
        }
    }

    public function test_inactive_membership_does_not_require_mfa(): void
    {
        $user = User::factory()->create();
        $clinic = Clinic::factory()->create(['status' => 'active']);
        $this->attach($user, $clinic, Role::findOrCreate('administrador', 'web'), 'inactive');

        $this->assertFalse($this->policy()->requiresMfa($user));
    }

    public function test_inactive_clinic_does_not_require_mfa(): void
    {
        $user = User::factory()->create();
        $clinic = Clinic::factory()->create(['status' => 'inactive']);
        $this->attach($user, $clinic, Role::findOrCreate('medico', 'web'));

        $this->assertFalse($this->policy()->requiresMfa($user));
    }

    public function test_non_web_role_guard_does_not_require_mfa(): void
    {
        $user = User::factory()->create();
        $clinic = Clinic::factory()->create(['status' => 'active']);
        $this->attach($user, $clinic, Role::findOrCreate('medico', 'api'));

        $this->assertFalse($this->policy()->requiresMfa($user));
    }

    public function test_global_clinical_role_without_membership_does_not_require_mfa(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('administrador', 'web'));

        $this->assertFalse($this->policy()->requiresMfa($user));
    }

    public function test_user_without_relevant_access_does_not_require_mfa(): void
    {
        $this->assertFalse($this->policy()->requiresMfa(User::factory()->create()));
    }

    private function policy(): MfaPolicy
    {
        return app(MfaPolicy::class);
    }

    private function attach(User $user, Clinic $clinic, Role $role, string $status = 'active'): void
    {
        $user->clinics()->attach($clinic->id, [
            'role_id' => $role->id,
            'membership_status' => $status,
        ]);
    }
}
