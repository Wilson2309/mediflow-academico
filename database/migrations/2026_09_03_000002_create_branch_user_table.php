<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_user', function (Blueprint $table) {
            $table->foreignId('branch_id');
            // Integrity witness for the two composite foreign keys. It does not
            // replace Clinic membership and does not contain authorization data.
            $table->foreignId('clinic_id');
            $table->foreignId('user_id');
            $table->timestamps();

            $table->primary(['branch_id', 'user_id']);
            $table->index(['branch_id', 'clinic_id']);
            $table->index(['clinic_id', 'user_id']);
            $table->index('user_id');

            $table->foreign(['branch_id', 'clinic_id'], 'branch_user_branch_clinic_foreign')
                ->references(['id', 'clinic_id'])
                ->on('branches')
                ->cascadeOnDelete();
            $table->foreign(['clinic_id', 'user_id'], 'branch_user_clinic_membership_foreign')
                ->references(['clinic_id', 'user_id'])
                ->on('clinic_user')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_user');
    }
};
