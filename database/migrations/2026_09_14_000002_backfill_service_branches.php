<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            DB::table('services')->orderBy('id')->lockForUpdate()->chunkById(100, function ($services) {
                foreach ($services as $service) {
                    $branches = DB::table('branches')->where('clinic_id', $service->clinic_id)
                        ->where('status', 'active')->orderBy('id')->pluck('id');
                    foreach ($branches as $branchId) {
                        $key = ['service_id' => $service->id, 'branch_id' => $branchId];
                        if (! DB::table('service_branch')->where($key)->exists()) {
                            DB::table('service_branch')->insert([
                                ...$key, 'clinic_id' => $service->clinic_id,
                                'created_at' => now(), 'updated_at' => now(),
                            ]);
                        }
                    }
                }
            });
        });
    }

    public function down(): void
    {
        // Reverting only this backfill must not erase subsequent business decisions.
    }
};
