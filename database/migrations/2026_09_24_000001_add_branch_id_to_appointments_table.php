<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            // Historical appointments have no reliable Branch witness.
            $table->foreignId('branch_id')->nullable();
            $table->index(['branch_id', 'clinic_id'], 'appointments_branch_clinic_index');
            $table->foreign(['branch_id', 'clinic_id'], 'appointments_branch_clinic_foreign')
                ->references(['id', 'clinic_id'])->on('branches')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropForeign(Schema::getConnection()->getDriverName() === 'sqlite'
                ? ['branch_id', 'clinic_id']
                : 'appointments_branch_clinic_foreign');
            $table->dropIndex('appointments_branch_clinic_index');
            $table->dropColumn('branch_id');
        });
    }
};
