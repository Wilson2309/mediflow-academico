<?php

namespace Database\Factories;

use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<PaymentTransaction> */
class PaymentTransactionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'payment_id' => Payment::factory(),
            'clinic_id' => fn (array $attributes) => Payment::findOrFail($attributes['payment_id'])->clinic_id,
            'type' => 'charge',
            'status' => 'pending',
            'method' => 'cash',
            'amount' => fn (array $attributes) => Payment::findOrFail($attributes['payment_id'])->amount,
            'currency' => 'USD',
            'original_transaction_id' => null,
            'idempotency_key' => fn () => (string) Str::uuid(),
            'request_fingerprint' => fn (array $attributes) => hash('sha256', json_encode([
                'payment_id' => $attributes['payment_id'], 'type' => $attributes['type'],
                'amount' => $attributes['amount'], 'currency' => $attributes['currency'],
                'method' => $attributes['method'], 'original_transaction_id' => $attributes['original_transaction_id'],
            ], JSON_THROW_ON_ERROR)),
            'occurred_at' => null,
            'created_by_user_id' => null,
            'external_reference' => null,
            'reason' => null,
            'failure_code' => null,
            'source' => 'manual',
            'success_type' => null,
        ];
    }

    public function withActor(User $actor): static
    {
        return $this->state(['created_by_user_id' => $actor->id]);
    }

    public function succeededCharge(): static
    {
        return $this->state(['type' => 'charge', 'status' => 'succeeded',
            'success_type' => 'charge', 'original_transaction_id' => null, 'occurred_at' => now()]);
    }

    public function succeededRefund(PaymentTransaction $charge): static
    {
        if ($charge->type !== 'charge' || $charge->status !== 'succeeded' || ! $charge->exists) {
            throw new \InvalidArgumentException('Refund fixtures require a persisted successful charge.');
        }

        return $this->state(['payment_id' => $charge->payment_id, 'clinic_id' => $charge->clinic_id,
            'type' => 'refund', 'status' => 'succeeded', 'success_type' => 'refund',
            'original_transaction_id' => $charge->id, 'amount' => $charge->amount,
            'currency' => $charge->currency, 'method' => $charge->method, 'occurred_at' => now(),
            'reason' => 'Fixture full refund']);
    }
}
