<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinic_user', function (Blueprint $table) {
            $table->foreignId('role_id')->nullable()->after('user_id')->index();
            $table->foreign('role_id')->references('id')->on('roles')->restrictOnDelete();
            $table->enum('membership_status', ['pending', 'active', 'inactive'])->default('active')->index();
        });
    }

    public function down(): void
    {
        Schema::table('clinic_user', function (Blueprint $table) {
            $table->dropForeign(['role_id']);
            $table->dropIndex(['role_id']);
            $table->dropIndex(['membership_status']);
            $table->dropColumn(['role_id', 'membership_status']);
        });
    }
};
