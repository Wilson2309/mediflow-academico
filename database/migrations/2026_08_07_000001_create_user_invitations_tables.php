<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->restrictOnDelete();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->foreignId('invited_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('existing_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('email');
            $table->string('phone', 30)->nullable();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamp('accepted_at')->nullable()->index();
            $table->timestamp('revoked_at')->nullable()->index();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['clinic_id', 'email']);
        });

        Schema::create('user_invitation_clinics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_invitation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('clinic_id')->constrained()->restrictOnDelete();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->char('pending_key', 64)->nullable()->unique();
            $table->timestamps();

            $table->unique(['user_invitation_id', 'clinic_id']);
            $table->index(['clinic_id', 'role_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_invitation_clinics');
        Schema::dropIfExists('user_invitations');
    }
};
