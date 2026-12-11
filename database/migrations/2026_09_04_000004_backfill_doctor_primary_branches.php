<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    public function up(): void
    {
        $missing = 0;
        DB::transaction(function () use (&$missing) {
            DB::table('doctors')->orderBy('id')->lockForUpdate()->chunkById(100, function ($doctors) use (&$missing) {
                foreach ($doctors as $doctor) {
                    // Re-entry preserves existing assignments, including inactive history.
                    if (DB::table('doctor_branch')->where('doctor_id', $doctor->id)->exists()) {
                        continue;
                    }
                    $primary = DB::table('branches')->where('clinic_id', $doctor->clinic_id)
                        ->where('is_primary', true)->where('status', 'active')->value('id');
                    if ($primary === null) {
                        $missing++;

                        continue;
                    }
                    DB::table('doctor_branch')->insert([
                        'doctor_id' => $doctor->id,
                        'branch_id' => $primary,
                        'clinic_id' => $doctor->clinic_id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
        });
        if ($missing > 0) {
            Log::warning('Doctor branch backfill: professionals without an active primary branch remain unconfigured.', ['count' => $missing]);
        }
    }

    public function down(): void
    {
        // A partial rollback must not erase professional assignments.
    }
};
