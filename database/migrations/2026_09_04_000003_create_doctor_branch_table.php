<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctor_branch', function (Blueprint $table) {
            $table->foreignId('doctor_id');
            $table->foreignId('branch_id');
            $table->foreignId('clinic_id');
            $table->timestamps();
            $table->primary(['doctor_id', 'branch_id']);
            $table->index(['doctor_id', 'clinic_id']);
            $table->index(['branch_id', 'clinic_id']);
            $table->foreign(['doctor_id', 'clinic_id'], 'doctor_branch_doctor_clinic_foreign')
                ->references(['id', 'clinic_id'])->on('doctors')->cascadeOnDelete();
            $table->foreign(['branch_id', 'clinic_id'], 'doctor_branch_branch_clinic_foreign')
                ->references(['id', 'clinic_id'])->on('branches')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_branch');
    }
};
