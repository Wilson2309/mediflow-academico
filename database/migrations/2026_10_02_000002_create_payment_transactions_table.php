<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $primary = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT';
        $id = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        $key = $sqlite ? 'VARCHAR(128) COLLATE BINARY' : 'VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin';
        $fingerprint = $sqlite ? 'CHAR(64) COLLATE BINARY' : 'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin';

        // Explicit DDL keeps the same named CHECK contracts on MySQL and SQLite.
        DB::statement("CREATE TABLE payment_transactions (
            id {$primary},
            clinic_id {$id} NOT NULL,
            payment_id {$id} NOT NULL,
            type VARCHAR(6) NOT NULL,
            status VARCHAR(9) NOT NULL DEFAULT 'pending',
            method VARCHAR(8) NOT NULL,
            amount DECIMAL(10, 2) NOT NULL,
            currency CHAR(3) NOT NULL DEFAULT 'USD',
            original_transaction_id {$id} NULL,
            idempotency_key {$key} NOT NULL,
            request_fingerprint {$fingerprint} NOT NULL,
            occurred_at DATETIME NULL,
            created_by_user_id {$id} NULL,
            external_reference VARCHAR(128) NULL,
            reason VARCHAR(500) NULL,
            failure_code VARCHAR(64) NULL,
            source VARCHAR(13) NOT NULL DEFAULT 'manual',
            success_type VARCHAR(6) NULL,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL,
            CONSTRAINT payment_transactions_id_payment_clinic_unique UNIQUE (id, payment_id, clinic_id),
            CONSTRAINT payment_transactions_idempotency_unique UNIQUE (clinic_id, payment_id, idempotency_key),
            CONSTRAINT payment_transactions_success_unique UNIQUE (payment_id, success_type),
            CONSTRAINT payment_transactions_clinic_foreign FOREIGN KEY (clinic_id) REFERENCES clinics (id) ON DELETE RESTRICT,
            CONSTRAINT payment_transactions_payment_clinic_foreign FOREIGN KEY (payment_id, clinic_id) REFERENCES payments (id, clinic_id) ON DELETE RESTRICT,
            CONSTRAINT payment_transactions_original_foreign FOREIGN KEY (original_transaction_id, payment_id, clinic_id) REFERENCES payment_transactions (id, payment_id, clinic_id) ON DELETE RESTRICT,
            CONSTRAINT payment_transactions_actor_foreign FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL,
            CONSTRAINT payment_transactions_type_check CHECK (type IN ('charge', 'refund')),
            CONSTRAINT payment_transactions_status_check CHECK (status IN ('pending', 'succeeded', 'failed', 'cancelled')),
            CONSTRAINT payment_transactions_method_check CHECK (method IN ('cash', 'card', 'transfer', 'other')),
            CONSTRAINT payment_transactions_amount_check CHECK (amount > 0),
            CONSTRAINT payment_transactions_currency_check CHECK (currency = 'USD'),
            CONSTRAINT payment_transactions_source_check CHECK (source IN ('manual', 'legacy_import')),
            CONSTRAINT payment_transactions_fingerprint_check CHECK (LENGTH(request_fingerprint) = 64),
            CONSTRAINT payment_transactions_key_check CHECK (LENGTH(idempotency_key) > 0),
            CONSTRAINT payment_transactions_origin_check CHECK (
                (type = 'charge' AND original_transaction_id IS NULL)
                OR (type = 'refund' AND original_transaction_id IS NOT NULL)),
            CONSTRAINT payment_transactions_success_check CHECK (
                (status = 'succeeded' AND success_type IS NOT NULL AND success_type = type)
                OR (status <> 'succeeded' AND success_type IS NULL)),
            CONSTRAINT payment_transactions_occurred_check CHECK (status <> 'succeeded' OR occurred_at IS NOT NULL)
        )".($sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin'));

        Schema::table('payment_transactions', function (Blueprint $table) {
            $table->index(['payment_id', 'clinic_id'], 'payment_transactions_payment_clinic_index');
            $table->index(['original_transaction_id', 'payment_id', 'clinic_id'], 'payment_transactions_original_index');
            $table->index(['clinic_id', 'status', 'occurred_at'], 'payment_transactions_clinic_status_occurred_index');
        });
    }

    public function down(): void
    {
        // Development only. Never drop a populated ledger to roll back production code.
        Schema::dropIfExists('payment_transactions');
    }
};
