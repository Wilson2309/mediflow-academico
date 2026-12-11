<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->enum('financial_source', ['legacy', 'transactional'])->default('legacy');
            $table->char('currency', 3)->nullable();
            $key = $table->string('creation_idempotency_key', 128)->nullable();
            $fingerprint = $table->char('creation_request_fingerprint', 64)->nullable();
            if (DB::connection()->getDriverName() !== 'sqlite') {
                $key->charset('ascii')->collation('ascii_bin');
                $fingerprint->charset('ascii')->collation('ascii_bin');
            }
            $table->unique(['id', 'clinic_id'], 'payments_id_clinic_unique');
            $table->unique(['clinic_id', 'creation_idempotency_key'], 'payments_creation_key_unique');
        });

        // SQLite supports an inline CHECK on ADD COLUMN, but not ALTER ADD CHECK.
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE payments ADD COLUMN is_principal INTEGER NULL
                CONSTRAINT payments_principal_value_check CHECK (is_principal IS NULL OR is_principal = 1)');
        } else {
            DB::statement('ALTER TABLE payments ADD COLUMN is_principal TINYINT UNSIGNED NULL,
                ADD CONSTRAINT payments_principal_value_check CHECK (is_principal IS NULL OR is_principal = 1)');
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->unique(['appointment_id', 'is_principal'], 'payments_appointment_principal_unique');
        });
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            // InnoDB can replace its implicit Appointment FK index with our new UNIQUE.
            // Give that legacy FK a replacement before removing the transition index.
            $hasAppointmentIndex = collect(Schema::getIndexes('payments'))->contains(
                fn ($index) => $index['name'] !== 'payments_appointment_principal_unique'
                    && ($index['columns'][0] ?? null) === 'appointment_id'
            );
            if (! $hasAppointmentIndex) {
                Schema::table('payments', function (Blueprint $table) {
                    $table->index('appointment_id', 'payments_appointment_id_index');
                });
            }
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique('payments_appointment_principal_unique');
            $table->dropUnique('payments_creation_key_unique');
            $table->dropUnique('payments_id_clinic_unique');
        });

        if (DB::connection()->getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE payments DROP CHECK payments_principal_value_check');
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['financial_source', 'currency', 'is_principal',
                'creation_idempotency_key', 'creation_request_fingerprint']);
        });
    }
};
