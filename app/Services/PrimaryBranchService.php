<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Clinic;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class PrimaryBranchService
{
    public function ensureForClinic(Clinic $clinic): Branch
    {
        return DB::transaction(function () use ($clinic): Branch {
            $lockedClinic = Clinic::query()
                ->lockForUpdate()
                ->findOrFail($clinic->getKey());

            $primaryBranch = Branch::query()
                ->where('clinic_id', $lockedClinic->id)
                ->where('is_primary', true)
                ->first();

            if ($primaryBranch) {
                return $primaryBranch;
            }

            try {
                return Branch::query()->create([
                    'clinic_id' => $lockedClinic->id,
                    'name' => $lockedClinic->name,
                    'status' => 'active',
                    'is_primary' => true,
                    'address' => $lockedClinic->address,
                    'country' => $lockedClinic->country,
                    'state' => $lockedClinic->state,
                    'city' => $lockedClinic->city,
                    'phone' => $lockedClinic->phone,
                    // Clinic email may be organizational, so it is intentionally not copied.
                    'email' => null,
                ]);
            } catch (QueryException $exception) {
                $primaryBranch = Branch::query()
                    ->where('clinic_id', $lockedClinic->id)
                    ->where('is_primary', true)
                    ->first();

                if (! $primaryBranch) {
                    throw $exception;
                }

                return $primaryBranch;
            }
        });
    }
}
