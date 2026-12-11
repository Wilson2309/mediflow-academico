<?php

namespace Database\Seeders;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Service;
use App\Models\User;
use App\Services\BranchAccessProvisioner;
use App\Services\PrimaryBranchService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Spatie\Permission\Models\Role;

class AcademicDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local') || DB::connection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('La demostración requiere un entorno local con SQLite.');
        }

        $password = getenv('ACADEMIC_DEMO_PASSWORD');
        if ($password === false || strlen($password) < 16) {
            throw new RuntimeException('Proporciona una contraseña local de al menos 16 caracteres.');
        }

        DB::transaction(function () use ($password): void {
            $clinic = Clinic::firstOrCreate(
                ['email' => 'clinica@example.test'],
                ['name' => 'Clínica de práctica', 'status' => 'active'],
            );
            $branch = app(PrimaryBranchService::class)->ensureForClinic($clinic);
            $administrator = User::firstOrCreate(
                ['email' => 'evaluador@example.test'],
                [
                    'name' => 'Evaluador de práctica',
                    'clinic_id' => $clinic->id,
                    'current_clinic_id' => $clinic->id,
                    'email_verified_at' => now(),
                    'status' => 'active',
                    'password' => Hash::make($password),
                ],
            );
            if ($administrator->wasRecentlyCreated) {
                $role = Role::findByName('administrador', 'web');
                $administrator->syncRoles([$role]);
                $administrator->clinics()->syncWithoutDetaching([
                    $clinic->id => ['role_id' => $role->id, 'membership_status' => 'active'],
                ]);
                app(BranchAccessProvisioner::class)->grantPrimaryAccess($administrator, $clinic);
            }

            Patient::firstOrCreate(
                ['clinic_id' => $clinic->id, 'email' => 'paciente@example.test'],
                ['first_name' => 'Paciente', 'last_name' => 'De práctica', 'status' => 'active'],
            );
            $doctor = Doctor::firstOrCreate(
                ['clinic_id' => $clinic->id, 'email' => 'medico@example.test'],
                ['name' => 'Profesional de práctica', 'status' => 'active'],
            );
            $service = Service::firstOrCreate(
                ['clinic_id' => $clinic->id, 'name' => 'Consulta de práctica'],
                ['price' => 25, 'duration_minutes' => 30, 'status' => 'active'],
            );

            $doctor->branches()->syncWithoutDetaching([$branch->id => ['clinic_id' => $clinic->id]]);
            $service->branches()->syncWithoutDetaching([$branch->id => ['clinic_id' => $clinic->id]]);
            $service->doctors()->syncWithoutDetaching([$doctor->id]);
        });
    }
}
