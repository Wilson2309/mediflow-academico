<?php

namespace Tests\Feature\Auth;

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = $this->activeClinicalUser();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('profile.mfa.show', absolute: false));
        $response->assertSessionHas('identity.mfa_enrollment_required', true);
        $response->assertSessionMissing('identity.mfa_verified_user_id');
        $response->assertSessionMissing('identity.mfa_verified_at');
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');

        $this->get('/')
            ->assertOk()
            ->assertSee('Iniciar sesión')
            ->assertDontSee('Ir al dashboard');
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    private function activeClinicalUser(): User
    {
        $clinic = Clinic::factory()->create(['status' => 'active']);
        $role = Role::findOrCreate('administrador', 'web');
        $user = User::factory()->create([
            'clinic_id' => $clinic->id,
            'current_clinic_id' => $clinic->id,
            'status' => 'active',
        ]);
        $user->syncRoles([$role]);
        $user->clinics()->syncWithoutDetaching([
            $clinic->id => [
                'role_id' => $role->id,
                'membership_status' => 'active',
            ],
        ]);

        return $user;
    }
}
