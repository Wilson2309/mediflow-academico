<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctor_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id');
            $table->foreignId('doctor_id');
            $table->foreignId('branch_id');
            $table->unsignedTinyInteger('weekday'); // ISO: Monday = 1, Sunday = 7.
            $table->time('start_time');
            $table->time('end_time');
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamps();
            $table->index(['doctor_id', 'clinic_id'], 'doctor_schedules_doctor_clinic_index');
            $table->index(['branch_id', 'clinic_id'], 'doctor_schedules_branch_clinic_index');
            $table->index(['clinic_id', 'doctor_id', 'branch_id', 'weekday', 'status'], 'doctor_schedules_lookup_index');
            // Historical blocks survive workplace detach while retaining tenant integrity.
            $table->foreign(['doctor_id', 'clinic_id'], 'doctor_schedules_doctor_clinic_foreign')
                ->references(['id', 'clinic_id'])->on('doctors')->restrictOnDelete();
            $table->foreign(['branch_id', 'clinic_id'], 'doctor_schedules_branch_clinic_foreign')
                ->references(['id', 'clinic_id'])->on('branches')->restrictOnDelete();
        });
        // No synthetic backfill: zero rows means the schedule is not configured.
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_schedules');
    }
};
