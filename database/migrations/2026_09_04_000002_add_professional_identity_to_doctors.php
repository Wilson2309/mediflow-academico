<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Fail before DDL: never merge or unlink ambiguous legacy identities.
        if (DB::table('doctors')->select('clinic_id', 'user_id')->whereNotNull('user_id')
            ->groupBy('clinic_id', 'user_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Doctor migration blocked: duplicate Clinic/User links require explicit reconciliation.');
        }

        Schema::table('doctors', function (Blueprint $table) {
            // Nullable for legacy professionals whose identity cannot be inferred.
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->unique(['clinic_id', 'user_id'], 'doctors_clinic_user_unique');
            $table->unique(['id', 'clinic_id'], 'doctors_id_clinic_unique');
            $table->dropForeign(['specialty_id']);
            $table->foreign('specialty_id')->references('id')->on('specialties')->restrictOnDelete();
        });

        DB::table('doctors')->whereNotNull('user_id')->orderBy('id')->chunkById(100, function ($doctors) {
            foreach ($doctors as $doctor) {
                $user = DB::table('users')->where('id', $doctor->user_id)->first(['name', 'email']);
                if ($user) {
                    DB::table('doctors')->where('id', $doctor->id)->update([
                        'name' => $user->name,
                        'email' => $user->email,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('doctors', function (Blueprint $table) {
            $table->dropForeign(['specialty_id']);
            $table->foreign('specialty_id')->references('id')->on('specialties')->nullOnDelete();
            $table->dropUnique('doctors_clinic_user_unique');
            $table->dropUnique('doctors_id_clinic_unique');
            $table->dropColumn(['name', 'email']);
        });
    }
};
