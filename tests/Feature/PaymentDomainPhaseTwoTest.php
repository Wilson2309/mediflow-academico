<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentDomainPhaseTwoTest extends TestCase
{
    use RefreshDatabase;

    public function test_schema_contains_only_the_transition_and_transaction_fields(): void
    {
        foreach ($this->paymentColumns() as $column) {
            $this->assertTrue(Schema::hasColumn('payments', $column));
        }
        $this->assertEqualsCanonicalizing(['id', 'clinic_id', 'payment_id', 'type', 'status', 'method',
            'amount', 'currency', 'original_transaction_id', 'idempotency_key', 'request_fingerprint',
            'occurred_at', 'created_by_user_id', 'external_reference', 'reason', 'failure_code',
            'source', 'success_type', 'created_at', 'updated_at'], Schema::getColumnListing('payment_transactions'));
        $this->assertSame(0, PaymentTransaction::count());
    }

    public function test_old_writer_omitting_new_fields_keeps_legacy_defaults_and_can_update(): void
    {
        $payment = Payment::factory()->create(['payment_status' => 'paid', 'payment_date' => null]);
        $payment->update(['amount' => '75.00', 'notes' => 'Legacy administrative update']);
        $payment->refresh();

        $this->assertSame('legacy', $payment->financial_source);
        $this->assertNull($payment->currency);
        $this->assertNull($payment->is_principal);
        $this->assertNull($payment->creation_idempotency_key);
        $this->assertNull($payment->creation_request_fingerprint);
        $this->assertSame('75.00', $payment->amount);
        $this->assertSame('paid', $payment->payment_status);
        $this->assertNull($payment->payment_date);
        $this->assertSame(0, PaymentTransaction::count());
    }

    public function test_schema_has_required_unique_and_child_indexes(): void
    {
        $indexes = collect(Schema::getIndexes('payment_transactions'))->keyBy('name');
        foreach ([
            'payment_transactions_id_payment_clinic_unique' => ['id', 'payment_id', 'clinic_id'],
            'payment_transactions_idempotency_unique' => ['clinic_id', 'payment_id', 'idempotency_key'],
            'payment_transactions_success_unique' => ['payment_id', 'success_type'],
        ] as $name => $columns) {
            // SQLite gives inline UNIQUE constraints internal autoindex names.
            $index = $indexes->first(fn ($index) => $index['columns'] === $columns);
            $this->assertNotNull($index);
            $this->assertTrue($index['unique']);
        }
        foreach ([
            'payment_transactions_payment_clinic_index' => ['payment_id', 'clinic_id'],
            'payment_transactions_original_index' => ['original_transaction_id', 'payment_id', 'clinic_id'],
            'payment_transactions_clinic_status_occurred_index' => ['clinic_id', 'status', 'occurred_at'],
        ] as $name => $columns) {
            $this->assertSame($columns, $indexes[$name]['columns']);
        }
        $paymentIndexes = collect(Schema::getIndexes('payments'))->keyBy('name');
        $this->assertSame(['id', 'clinic_id'], $paymentIndexes['payments_id_clinic_unique']['columns']);
        $this->assertTrue($paymentIndexes['payments_id_clinic_unique']['unique']);
        $this->assertSame(['appointment_id', 'is_principal'], $paymentIndexes['payments_appointment_principal_unique']['columns']);
        $this->assertTrue($paymentIndexes['payments_appointment_principal_unique']['unique']);
        $this->assertSame(['clinic_id', 'creation_idempotency_key'], $paymentIndexes['payments_creation_key_unique']['columns']);
        $this->assertTrue($paymentIndexes['payments_creation_key_unique']['unique']);
    }

    public function test_schema_foreign_keys_witness_owner_origin_and_preserve_history(): void
    {
        $foreignKeys = collect(Schema::getForeignKeys('payment_transactions'));
        foreach ([
            [['payment_id', 'clinic_id'], 'payments', ['id', 'clinic_id'], 'restrict'],
            [['original_transaction_id', 'payment_id', 'clinic_id'], 'payment_transactions', ['id', 'payment_id', 'clinic_id'], 'restrict'],
            [['clinic_id'], 'clinics', ['id'], 'restrict'],
            [['created_by_user_id'], 'users', ['id'], 'set null'],
        ] as [$columns, $table, $parents, $onDelete]) {
            $foreign = $foreignKeys->first(fn ($key) => $key['columns'] === $columns);
            $this->assertNotNull($foreign);
            $this->assertSame($table, $foreign['foreign_table']);
            $this->assertSame($parents, $foreign['foreign_columns']);
            $this->assertSame($onDelete, strtolower($foreign['on_delete']));
        }
        $this->assertCount(4, $foreignKeys);
    }

    public function test_new_payment_security_fields_are_not_mass_assignable(): void
    {
        $payment = new Payment;
        foreach ($this->paymentColumns() as $column) {
            $this->assertFalse($payment->isFillable($column));
        }
        $this->assertSame([], (new PaymentTransaction)->getFillable());
        $this->assertTrue((new PaymentTransaction)->isGuarded('payment_id'));
    }

    public function test_trusted_explicit_transactional_payment_fields_and_principal_cast(): void
    {
        $payment = Payment::factory()->forAppointment(Appointment::factory()->create())->create();
        $payment->forceFill(['financial_source' => 'transactional', 'currency' => 'USD', 'is_principal' => 1,
            'creation_idempotency_key' => 'obligation-key', 'creation_request_fingerprint' => hash('sha256', 'fixture')])->save();

        $this->assertSame('transactional', $payment->fresh()->financial_source);
        $this->assertTrue($payment->fresh()->is_principal);
        $this->assertSame(0, PaymentTransaction::count());
    }

    public function test_default_transaction_factory_is_tenant_consistent_without_account_grants(): void
    {
        $before = [User::count(), DB::table('clinic_user')->count(), DB::table('branch_user')->count(),
            DB::table('doctors')->count(), Appointment::count()];
        $transaction = PaymentTransaction::factory()->create();

        $this->assertSame($transaction->payment->clinic_id, $transaction->clinic_id);
        $this->assertSame('charge', $transaction->type);
        $this->assertSame('pending', $transaction->status);
        $this->assertSame('cash', $transaction->method);
        $this->assertSame('USD', $transaction->currency);
        $this->assertSame('manual', $transaction->source);
        $this->assertGreaterThan(0, (float) $transaction->amount);
        $this->assertNull($transaction->created_by_user_id);
        $this->assertNull($transaction->occurred_at);
        $this->assertNull($transaction->success_type);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $transaction->request_fingerprint);
        $this->assertSame($before, [User::count(), DB::table('clinic_user')->count(), DB::table('branch_user')->count(),
            DB::table('doctors')->count(), Appointment::count()]);
    }

    public function test_factory_reuses_explicit_payment_without_creating_extra_owner(): void
    {
        $payment = Payment::factory()->create(['service_id' => null]);
        $before = [Payment::count(), Clinic::count(), Patient::count()];
        $transaction = PaymentTransaction::factory()->for($payment)->create();

        $this->assertSame($payment->id, $transaction->payment_id);
        $this->assertSame($payment->clinic_id, $transaction->clinic_id);
        $this->assertSame($before, [Payment::count(), Clinic::count(), Patient::count()]);
    }

    public function test_successful_factory_states_and_relations_preserve_the_original_charge(): void
    {
        $actor = User::factory()->create();
        $charge = PaymentTransaction::factory()->withActor($actor)->succeededCharge()->create();
        $refund = PaymentTransaction::factory()->withActor($actor)->succeededRefund($charge)->create();

        $this->assertSame($charge->payment_id, $refund->payment_id);
        $this->assertSame($charge->clinic_id, $refund->clinic_id);
        $this->assertSame($charge->amount, $refund->amount);
        $this->assertSame('charge', $charge->fresh()->success_type);
        $this->assertSame('succeeded', $charge->fresh()->status);
        $this->assertSame('refund', $refund->success_type);
        $this->assertSame($charge->id, $refund->originalTransaction->id);
        $this->assertSame($refund->id, $charge->refundTransactions()->sole()->id);
        $this->assertSame($actor->id, $charge->createdBy->id);
        $this->assertSame($charge->clinic_id, $charge->clinic->id);
        $this->assertCount(2, $charge->payment->transactions);
        $this->assertNotNull($refund->occurred_at);
    }

    public function test_refund_state_requires_a_persisted_successful_charge(): void
    {
        $pending = PaymentTransaction::factory()->create();
        $this->expectException(\InvalidArgumentException::class);
        PaymentTransaction::factory()->succeededRefund($pending);
    }

    public function test_transaction_payment_clinic_witness_rejects_forgery(): void
    {
        $payment = Payment::factory()->create();
        $other = Clinic::factory()->create();
        $this->rejects(fn () => $this->insertTransaction(['payment_id' => $payment->id, 'clinic_id' => $other->id]));
        $this->assertSame(0, PaymentTransaction::count());
    }

    #[DataProvider('originalMismatchCases')]
    public function test_original_reference_cannot_cross_payment_or_clinic(bool $otherClinic): void
    {
        $charge = PaymentTransaction::factory()->succeededCharge()->create();
        $payment = Payment::factory()->create($otherClinic ? [] : ['clinic_id' => $charge->clinic_id]);
        $this->rejects(fn () => $this->insertTransaction(['payment_id' => $payment->id, 'clinic_id' => $payment->clinic_id,
            'type' => 'refund', 'original_transaction_id' => $charge->id]));
        $this->assertSame(1, PaymentTransaction::count());
    }

    public static function originalMismatchCases(): array
    {
        return ['same Clinic different Payment' => [false], 'different Clinic and Payment' => [true]];
    }

    public function test_idempotency_key_is_unique_per_clinic_and_payment(): void
    {
        $transaction = PaymentTransaction::factory()->create(['idempotency_key' => 'same-key']);
        $this->rejects(fn () => $this->insertTransaction(['payment_id' => $transaction->payment_id,
            'clinic_id' => $transaction->clinic_id, 'idempotency_key' => 'same-key']));
        $this->assertSame(1, PaymentTransaction::count());
    }

    public function test_transaction_key_can_be_reused_on_other_payments_and_clinics(): void
    {
        $first = PaymentTransaction::factory()->create(['idempotency_key' => 'same-key']);
        $sameClinic = Payment::factory()->create(['clinic_id' => $first->clinic_id]);
        PaymentTransaction::factory()->for($sameClinic)->create(['idempotency_key' => 'same-key']);
        PaymentTransaction::factory()->create(['idempotency_key' => 'same-key']);
        $this->assertSame(3, PaymentTransaction::count());
    }

    public function test_idempotency_keys_are_case_sensitive_on_both_engines(): void
    {
        $transaction = PaymentTransaction::factory()->create(['idempotency_key' => 'Key-A']);
        PaymentTransaction::factory()->for($transaction->payment)->create(['idempotency_key' => 'key-a']);
        $this->assertSame(2, PaymentTransaction::count());
    }

    public function test_creation_key_is_clinic_scoped_nullable_and_case_sensitive(): void
    {
        $first = Payment::factory()->create();
        $first->forceFill(['creation_idempotency_key' => 'Key-A'])->save();
        $second = Payment::factory()->create(['clinic_id' => $first->clinic_id]);
        $this->rejects(fn () => DB::table('payments')->where('id', $second->id)->update(['creation_idempotency_key' => 'Key-A']));
        $second->forceFill(['creation_idempotency_key' => 'key-a'])->save();
        Payment::factory()->create()->forceFill(['creation_idempotency_key' => 'Key-A'])->save();
        Payment::factory()->count(2)->create(['clinic_id' => $first->clinic_id]);
        $this->assertSame(5, Payment::count());
    }

    public function test_principal_unique_preserves_plural_legacy_rows_and_unlinked_payments(): void
    {
        $appointment = Appointment::factory()->create();
        $payments = Payment::factory()->count(3)->forAppointment($appointment)->create();
        $payments[0]->forceFill(['is_principal' => 1])->save();
        $this->rejects(fn () => DB::table('payments')->where('id', $payments[1]->id)->update(['is_principal' => 1]));
        Payment::factory()->count(3)->create();

        $this->assertCount(3, $appointment->payments);
        $this->assertSame(1, $appointment->payments()->where('is_principal', 1)->count());
        $this->assertSame(2, $appointment->payments()->whereNull('is_principal')->count());
        $this->assertSame(3, Payment::whereNull('appointment_id')->count());
    }

    #[DataProvider('invalidPrincipals')]
    public function test_principal_value_domain_rejects_non_null_values_other_than_one(int $value): void
    {
        $payment = Payment::factory()->create();
        $this->rejects(fn () => DB::table('payments')->where('id', $payment->id)->update(['is_principal' => $value]));
        $this->assertNull($payment->fresh()->is_principal);
    }

    public static function invalidPrincipals(): array
    {
        return [[0], [2], [-1]];
    }

    public function test_only_one_successful_charge_and_refund_are_allowed_per_payment(): void
    {
        $charge = PaymentTransaction::factory()->succeededCharge()->create();
        $this->rejects(fn () => $this->insertTransaction(['payment_id' => $charge->payment_id, 'clinic_id' => $charge->clinic_id,
            'status' => 'succeeded', 'success_type' => 'charge', 'occurred_at' => now()->format('Y-m-d H:i:s')]));
        $refund = PaymentTransaction::factory()->succeededRefund($charge)->create();
        $this->rejects(fn () => $this->insertTransaction(['payment_id' => $charge->payment_id, 'clinic_id' => $charge->clinic_id,
            'type' => 'refund', 'status' => 'succeeded', 'success_type' => 'refund',
            'original_transaction_id' => $charge->id, 'occurred_at' => now()->format('Y-m-d H:i:s')]));
        $this->assertCount(2, $charge->payment->transactions);
        $this->assertSame($charge->id, $refund->original_transaction_id);
    }

    public function test_multiple_pending_failed_and_cancelled_attempts_remain_valid(): void
    {
        $payment = Payment::factory()->create();
        foreach (['pending', 'failed', 'cancelled'] as $status) {
            PaymentTransaction::factory()->count(2)->for($payment)->create(['status' => $status]);
        }
        $this->assertSame(6, $payment->transactions()->whereNull('success_type')->count());
    }

    #[DataProvider('invalidTransactionValues')]
    public function test_transaction_db_checks_reject_invalid_contracts(array $overrides): void
    {
        $payment = Payment::factory()->create();
        $this->rejects(fn () => $this->insertTransaction(array_replace(['payment_id' => $payment->id,
            'clinic_id' => $payment->clinic_id], $overrides)));
        $this->assertSame(0, PaymentTransaction::count());
    }

    public static function invalidTransactionValues(): array
    {
        return [
            'adjustment' => [['type' => 'adjustment']],
            'uppercase type' => [['type' => 'CHARGE']],
            'processing' => [['status' => 'processing']],
            'refunded status' => [['status' => 'refunded']],
            'QR method' => [['method' => 'qr']],
            'zero' => [['amount' => '0.00']],
            'negative' => [['amount' => '-1.00']],
            'non USD' => [['currency' => 'EUR']],
            'currency NULL' => [['currency' => null]],
            'unknown source' => [['source' => 'provider']],
            'key NULL' => [['idempotency_key' => null]],
            'key empty' => [['idempotency_key' => '']],
            'fingerprint NULL' => [['request_fingerprint' => null]],
            'fingerprint short' => [['request_fingerprint' => 'abc']],
            'refund without origin' => [['type' => 'refund']],
            'success without marker' => [['status' => 'succeeded', 'occurred_at' => '2026-10-02 10:00:00']],
            'marker without success' => [['success_type' => 'charge']],
            'wrong success marker' => [['status' => 'succeeded', 'success_type' => 'refund', 'occurred_at' => '2026-10-02 10:00:00']],
            'success without time' => [['status' => 'succeeded', 'success_type' => 'charge']],
        ];
    }

    public function test_update_cannot_bypass_success_consistency_or_uniqueness(): void
    {
        $charge = PaymentTransaction::factory()->succeededCharge()->create();
        $attempt = PaymentTransaction::factory()->for($charge->payment)->create();
        $this->rejects(fn () => DB::table('payment_transactions')->where('id', $attempt->id)->update(['status' => 'succeeded']));
        $this->rejects(fn () => DB::table('payment_transactions')->where('id', $attempt->id)->update([
            'status' => 'succeeded', 'success_type' => 'charge', 'occurred_at' => now()->format('Y-m-d H:i:s')]));
        $this->assertSame('pending', $attempt->fresh()->status);
    }

    public function test_charge_cannot_reference_an_original_transaction(): void
    {
        $charge = PaymentTransaction::factory()->succeededCharge()->create();
        $this->rejects(fn () => $this->insertTransaction(['payment_id' => $charge->payment_id,
            'clinic_id' => $charge->clinic_id, 'original_transaction_id' => $charge->id]));
    }

    public function test_payment_and_original_deletion_cannot_cascade_financial_history(): void
    {
        $charge = PaymentTransaction::factory()->succeededCharge()->create();
        PaymentTransaction::factory()->succeededRefund($charge)->create();
        $this->rejects(fn () => DB::table('payments')->where('id', $charge->payment_id)->delete());
        $this->rejects(fn () => DB::table('payment_transactions')->where('id', $charge->id)->delete());
        $this->rejects(fn () => DB::table('clinics')->where('id', $charge->clinic_id)->delete());
        $this->assertSame(2, PaymentTransaction::count());
    }

    public function test_deleting_actor_nullifies_only_actor_reference_and_preserves_movement(): void
    {
        $actor = User::factory()->create();
        $transaction = PaymentTransaction::factory()->withActor($actor)->create();
        $before = $transaction->fresh()->getAttributes();
        $actor->delete();
        $after = $transaction->fresh()->getAttributes();
        $before['created_by_user_id'] = null;

        $this->assertSame($before, $after);
        $this->assertSame(1, PaymentTransaction::count());
    }

    public function test_migration_on_pre_phase_two_schema_preserves_legacy_rows_and_old_writers(): void
    {
        $this->downFoundation();
        $appointment = Appointment::factory()->create();
        foreach (['pending', 'paid', 'refunded', 'cancelled'] as $status) {
            Payment::factory()->forAppointment($appointment)->create(['payment_status' => $status,
                'payment_date' => null, 'amount' => '0.00', 'service_id' => null]);
        }
        // Independent legacy FKs intentionally remain unchanged, including existing inconsistencies.
        Payment::factory()->forAppointment($appointment)->create(['patient_id' => Patient::factory()->create()->id]);
        $before = DB::table('payments')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $this->upFoundation();
        $after = DB::table('payments')->orderBy('id')->get()->map(fn ($row) => array_diff_key((array) $row,
            array_flip($this->paymentColumns())))->all();

        $this->assertSame($before, $after);
        $this->assertSame(5, Payment::where('financial_source', 'legacy')->count());
        $this->assertSame(0, Payment::whereNotNull('is_principal')->count());
        $this->assertSame(0, Payment::whereNotNull('currency')->count());
        $this->assertSame(0, PaymentTransaction::count());
        $this->test_old_writer_omitting_new_fields_keeps_legacy_defaults_and_can_update();
    }

    public function test_migration_rollback_and_reinstall_preserve_legacy_payment_data(): void
    {
        $payment = Payment::factory()->create(['amount' => '42.50']);
        $before = DB::table('payments')->where('id', $payment->id)->first();
        $this->downFoundation();
        foreach ($this->paymentColumns() as $column) {
            $this->assertFalse(Schema::hasColumn('payments', $column));
        }
        $this->assertFalse(Schema::hasTable('payment_transactions'));
        $this->assertSame('42.5', rtrim(rtrim((string) DB::table('payments')->where('id', $payment->id)->value('amount'), '0'), '.'));
        $this->upFoundation();

        $this->assertEquals($before, DB::table('payments')->where('id', $payment->id)->first());
        $this->assertSame(0, PaymentTransaction::count());
    }

    private function paymentColumns(): array
    {
        return ['financial_source', 'currency', 'is_principal', 'creation_idempotency_key', 'creation_request_fingerprint'];
    }

    private function insertTransaction(array $overrides): void
    {
        $attributes = PaymentTransaction::factory()->make($overrides)->getAttributes();
        DB::table('payment_transactions')->insert($attributes);
    }

    private function rejects(callable $write): void
    {
        try {
            $write();
            $this->fail('The database accepted a forbidden financial relationship or value.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    private function upFoundation(): void
    {
        (require database_path('migrations/2026_10_02_000001_add_payment_transition_foundation.php'))->up();
        (require database_path('migrations/2026_10_02_000002_create_payment_transactions_table.php'))->up();
    }

    private function downFoundation(): void
    {
        (require database_path('migrations/2026_10_02_000002_create_payment_transactions_table.php'))->down();
        (require database_path('migrations/2026_10_02_000001_add_payment_transition_foundation.php'))->down();
    }
}
