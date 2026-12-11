<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Request-local, read-only scope. NULL is never an operational Branch. */
final class BranchReadScope
{
    private function __construct(
        public readonly int $clinicId,
        public readonly Collection $branches,
        public readonly bool $organization,
        public readonly string $mode,
        public readonly ?int $branchId,
    ) {}

    public static function forRequest(Request $request, string $permission, bool $allowUnlinked = false): self
    {
        $data = $request->validate([
            'clinic_id' => ['prohibited'],
            'branch_ids' => ['prohibited'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'scope' => ['bail', 'nullable', 'string', Rule::in(array_merge(['branch', 'all_authorized', 'historical', 'legacy'], $allowUnlinked ? ['unlinked'] : []))],
        ]);
        $access = self::forActor($request->user(), $permission);
        $mode = $data['scope'] ?? 'branch';
        $id = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        if ($id !== null) {
            abort_unless($access->branches->contains('id', $id), 404);
        }
        if (in_array($mode, ['branch', 'historical'], true)) {
            $active = $access->branches->where('status', 'active');
            if ($mode === 'historical') {
                abort_unless($id !== null, 404);
            } elseif ($id === null) {
                $current = User::whereKey($request->user()->id)->value('current_branch_id');
                $id = $active->contains('id', $current) ? (int) $current : $active->first()?->id;
            } else {
                abort_unless($active->contains('id', $id), 404);
            }
        } else {
            abort_if($id !== null, 422);
        }
        abort_if($mode === 'legacy' && ! $access->organization, 404);

        return new self($access->clinicId, $access->branches, $access->organization, $mode, $id);
    }

    /** Direct resource access uses current grants, independently of UI selection. */
    public static function forActor(User $actor, string $permission): self
    {
        [$fresh, $clinic] = app(ClinicOperationContext::class)->resolve($actor, $permission);
        $branches = Branch::where('clinic_id', $clinic->id)
            ->whereIn('id', DB::table('branch_user')->where('clinic_id', $clinic->id)->where('user_id', $fresh->id)->select('branch_id'))
            ->orderByDesc('is_primary')->orderBy('id')->get();
        $organization = $branches->isNotEmpty()
            && ! Branch::where('clinic_id', $clinic->id)->whereNotIn('id', $branches->modelKeys())->exists();

        return new self((int) $clinic->id, $branches, $organization, 'access', null);
    }

    public function appointments(Builder $query): Builder
    {
        $query->where('appointments.clinic_id', $this->clinicId);

        return match ($this->mode) {
            'legacy' => $query->whereNull('appointments.branch_id'),
            'unlinked' => $query->whereRaw('1 = 0'),
            'all_authorized' => $query->whereIn('appointments.branch_id', $this->branches->where('status', 'active')->modelKeys()),
            'access' => $query->where(function (Builder $q): void {
                $q->whereIn('appointments.branch_id', $this->branches->modelKeys());
                if ($this->organization) {
                    $q->orWhereNull('appointments.branch_id');
                }
            }),
            default => $this->branchId === null ? $query->whereRaw('1 = 0') : $query->where('appointments.branch_id', $this->branchId),
        };
    }

    public function payments(Builder $query): Builder
    {
        return $query->where('payments.clinic_id', $this->clinicId)->where(function (Builder $q): void {
            $q->whereHas('appointment', fn (Builder $a) => $this->appointments($a));
            if ($this->organization && in_array($this->mode, ['access', 'legacy'], true)) {
                $q->orWhereNull('payments.appointment_id');
            }
        });
    }

    public function consultations(Builder $query): Builder
    {
        return $query->whereHas('patient', fn (Builder $p) => $p->where('clinic_id', $this->clinicId))
            ->where(function (Builder $q): void {
                $q->whereHas('appointment', fn (Builder $a) => $this->appointments($a));
                // Standalone clinical records retain their existing Clinic policy.
                if (in_array($this->mode, ['access', 'unlinked', 'legacy'], true)) {
                    $q->orWhereNull('consultations.appointment_id');
                }
            });
    }

    public function prescriptions(Builder $query): Builder
    {
        return $query->whereHas('patient', fn (Builder $p) => $p->where('clinic_id', $this->clinicId))
            ->where(function (Builder $q): void {
                $q->whereHas('consultation', fn (Builder $c) => $this->consultations($c));
                if ($this->organization && $this->mode === 'legacy') {
                    $q->orWhereNull('consultation_id');
                }
            });
    }

    public function viewData(): array
    {
        return ['branchScope' => $this];
    }

    public function label(): string
    {
        return match ($this->mode) {
            'all_authorized' => 'Todas mis sucursales activas',
            'legacy' => 'Sin sucursal / histórico organizacional',
            'unlinked' => 'Consultas independientes de la clínica',
            default => $this->branches->firstWhere('id', $this->branchId)?->name ?? 'Sin sucursales autorizadas',
        };
    }
}
