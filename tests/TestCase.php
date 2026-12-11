<?php

namespace Tests;

use App\Models\User;
use App\Support\Identity\MfaPolicy;
use Database\Seeders\PermissionSeeder;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (Schema::hasTable(config('permission.table_names.permissions', 'permissions'))) {
            $this->seed(PermissionSeeder::class);
        }
    }

    public function actingAs(UserContract $user, $guard = null)
    {
        if ($user instanceof User && ! $user->roles()->exists()) {
            $user->assignRole('administrador');
        }

        $response = parent::actingAs($user, $guard);

        if ($user instanceof User
            && ($guard === null || $guard === 'web')
            && app(MfaPolicy::class)->requiresMfa($user)) {
            if (! $user->hasMfaEnabled()) {
                $user->forceFill([
                    'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
                    'two_factor_confirmed_at' => now(),
                ])->saveQuietly();
            }

            $this->withSession([
                'identity.mfa_verified_user_id' => (int) $user->getKey(),
                'identity.mfa_verified_at' => now()->timestamp,
            ]);
        }

        return $response;
    }

    protected function actingAsWithoutMfaVerification(User $user, $guard = null)
    {
        if (! $user->roles()->exists()) {
            $user->assignRole('administrador');
        }

        return parent::actingAs($user, $guard);
    }
}
