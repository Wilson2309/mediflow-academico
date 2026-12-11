<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Technical, global inventory. Returns aggregate counts only and never repairs data. */
final class PaymentLegacyInventory
{
    public function counts(): array
    {
        $totals = DB::table('payments')->selectRaw('COUNT(*) AS total_payments')
            ->selectRaw('COALESCE(SUM(CASE WHEN appointment_id IS NOT NULL THEN 1 ELSE 0 END), 0) AS linked_to_appointment')
            ->selectRaw('COALESCE(SUM(CASE WHEN appointment_id IS NULL THEN 1 ELSE 0 END), 0) AS unlinked_from_appointment')
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_status = 'paid' AND payment_date IS NULL THEN 1 ELSE 0 END), 0) AS paid_without_payment_date")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_status = 'refunded' AND payment_date IS NULL THEN 1 ELSE 0 END), 0) AS refunded_without_payment_date")
            ->selectRaw('COALESCE(SUM(CASE WHEN amount <= 0 THEN 1 ELSE 0 END), 0) AS non_positive_amount');

        $statuses = ['pending', 'paid', 'cancelled', 'refunded'];
        $methods = ['cash', 'card', 'transfer', 'other'];
        foreach ($statuses as $status) {
            $totals->selectRaw('COALESCE(SUM(CASE WHEN payment_status = ? THEN 1 ELSE 0 END), 0) AS status_'.$status, [$status]);
        }
        foreach ($methods as $method) {
            $totals->selectRaw('COALESCE(SUM(CASE WHEN payment_method = ? THEN 1 ELSE 0 END), 0) AS method_'.$method, [$method]);
        }
        $totals = $totals->first();

        $groups = DB::table('payments')->whereNotNull('appointment_id')
            ->groupBy('appointment_id')->havingRaw('COUNT(*) > 1')
            ->selectRaw('COUNT(*) AS payment_rows')
            ->selectRaw("MAX(CASE WHEN payment_status IN ('paid', 'refunded') THEN 1 ELSE 0 END) AS has_settled_history");
        $duplicates = DB::query()->fromSub($groups, 'duplicate_groups')
            ->selectRaw('COUNT(*) AS appointment_groups_with_multiple_payments')
            ->selectRaw('COALESCE(SUM(payment_rows), 0) AS rows_in_duplicate_appointment_groups')
            ->selectRaw('COALESCE(SUM(has_settled_history), 0) AS duplicate_groups_with_settled_history')->first();

        $mismatches = DB::table('payments as p')
            ->leftJoin('patients as patient', 'patient.id', '=', 'p.patient_id')
            ->leftJoin('appointments as appointment', 'appointment.id', '=', 'p.appointment_id')
            ->leftJoin('services as service', 'service.id', '=', 'p.service_id')
            ->selectRaw('COALESCE(SUM(CASE WHEN p.clinic_id <> patient.clinic_id THEN 1 ELSE 0 END), 0) AS patient_clinic_mismatch')
            ->selectRaw('COALESCE(SUM(CASE WHEN p.clinic_id <> appointment.clinic_id THEN 1 ELSE 0 END), 0) AS appointment_clinic_mismatch')
            ->selectRaw('COALESCE(SUM(CASE WHEN p.clinic_id <> service.clinic_id THEN 1 ELSE 0 END), 0) AS service_clinic_mismatch')
            ->selectRaw('COALESCE(SUM(CASE WHEN p.patient_id <> appointment.patient_id THEN 1 ELSE 0 END), 0) AS appointment_patient_mismatch')
            ->selectRaw('COALESCE(SUM(CASE WHEN p.service_id IS NOT NULL AND appointment.service_id IS NOT NULL AND p.service_id <> appointment.service_id THEN 1 ELSE 0 END), 0) AS appointment_service_mismatch')
            ->first();

        return [
            'total_payments' => (int) $totals->total_payments,
            'linked_to_appointment' => (int) $totals->linked_to_appointment,
            'unlinked_from_appointment' => (int) $totals->unlinked_from_appointment,
            'by_status' => array_combine($statuses, array_map(fn ($status) => (int) $totals->{'status_'.$status}, $statuses)),
            'by_method' => array_combine($methods, array_map(fn ($method) => (int) $totals->{'method_'.$method}, $methods)),
            'appointment_groups_with_multiple_payments' => (int) $duplicates->appointment_groups_with_multiple_payments,
            'rows_in_duplicate_appointment_groups' => (int) $duplicates->rows_in_duplicate_appointment_groups,
            'duplicate_groups_with_settled_history' => (int) $duplicates->duplicate_groups_with_settled_history,
            'paid_without_payment_date' => (int) $totals->paid_without_payment_date,
            'refunded_without_payment_date' => (int) $totals->refunded_without_payment_date,
            'non_positive_amount' => (int) $totals->non_positive_amount,
            'patient_clinic_mismatch' => (int) $mismatches->patient_clinic_mismatch,
            'appointment_clinic_mismatch' => (int) $mismatches->appointment_clinic_mismatch,
            'service_clinic_mismatch' => (int) $mismatches->service_clinic_mismatch,
            'appointment_patient_mismatch' => (int) $mismatches->appointment_patient_mismatch,
            'appointment_service_mismatch' => (int) $mismatches->appointment_service_mismatch,
        ];
    }
}
