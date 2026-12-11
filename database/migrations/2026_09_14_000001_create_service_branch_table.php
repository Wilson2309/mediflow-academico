<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->unique(['id', 'clinic_id']);
        });

        Schema::create('service_branch', function (Blueprint $table) {
            $table->foreignId('service_id');
            $table->foreignId('branch_id');
            $table->foreignId('clinic_id');
            $table->timestamps();
            $table->primary(['service_id', 'branch_id']);
            $table->index(['service_id', 'clinic_id']);
            $table->index(['branch_id', 'clinic_id']);
            $table->foreign(['service_id', 'clinic_id'], 'service_branch_service_clinic_foreign')
                ->references(['id', 'clinic_id'])->on('services')->cascadeOnDelete();
            $table->foreign(['branch_id', 'clinic_id'], 'service_branch_branch_clinic_foreign')
                ->references(['id', 'clinic_id'])->on('branches')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_branch');
        Schema::table('services', function (Blueprint $table) {
            $table->dropUnique(['id', 'clinic_id']);
        });
    }
};
