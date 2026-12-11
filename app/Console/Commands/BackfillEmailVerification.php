<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Identity\EmailNormalizer;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class BackfillEmailVerification extends Command
{
    protected $signature = 'identity:backfill-email-verification {--dry-run : Report only (default)} {--apply : Mark only validated eligible users}';

    protected $description = 'Safely backfill verification for canonical legacy identities.';

    public function handle(): int
    {
        $users = User::query()->with(['memberships.role', 'memberships.clinic', 'roles'])->get();
        $duplicates = [];
        $invalid = 0;
        $emails = [];

        foreach ($users as $user) {
            try {
                $normalized = EmailNormalizer::normalize($user->email);
            } catch (Throwable) {
                $invalid++;

                continue;
            }

            if (! filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
                $invalid++;

                continue;
            }

            $emails[$normalized] = ($emails[$normalized] ?? 0) + 1;
        }

        $duplicates = array_filter($emails, static fn (int $count): bool => $count > 1);
        $eligible = collect();
        $clinical = 0;
        $superAdmins = 0;
        $orphans = 0;

        foreach ($users->whereNull('email_verified_at')->where('status', 'active') as $user) {
            $hasClinicalMembership = $user->memberships->contains(static fn ($membership): bool => $membership->membership_status === 'active'
                && $membership->role_id !== null
                && $membership->role?->guard_name === 'web'
                && $membership->clinic?->status === 'active'
            );
            $isSuperAdmin = $user->roles->contains(static fn ($role): bool => $role->name === 'super_admin' && $role->guard_name === 'web'
            );

            if ($hasClinicalMembership || $isSuperAdmin) {
                $eligible->push($user->getKey());
                $clinical += (int) $hasClinicalMembership;
                $superAdmins += (int) $isSuperAdmin;
            } elseif ($user->memberships->isEmpty()) {
                $orphans++;
            }
        }

        $summary = [
            'total_users' => $users->count(),
            'already_verified' => $users->whereNotNull('email_verified_at')->count(),
            'eligible' => $eligible->count(),
            'not_eligible' => $users->whereNull('email_verified_at')->count() - $eligible->count(),
            'orphans' => $orphans,
            'invalid' => $invalid,
            'normalized_duplicates' => count($duplicates),
            'eligible_super_admins' => $superAdmins,
            'eligible_clinical_users' => $clinical,
        ];

        foreach ($summary as $label => $count) {
            $this->line("{$label}: {$count}");
        }

        if ($invalid > 0 || $duplicates !== []) {
            $this->error('Backfill blocked: normalized email data is inconsistent.');

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $this->info('Dry run completed. No data was changed.');

            return self::SUCCESS;
        }

        $verificationTimestamp = now();

        try {
            $changed = $this->applyBackfill($eligible->all(), $verificationTimestamp);
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Backfill failed. No data was changed.');

            return self::FAILURE;
        }

        $this->info("updated: {$changed}");
        $this->info('Backfill applied.');

        return self::SUCCESS;
    }

    /**
     * Apply the backfill against the same eligible identities that were reported.
     *
     * @param  array<int, int|string>  $eligibleIds
     */
    protected function applyBackfill(array $eligibleIds, CarbonInterface $verificationTimestamp): int
    {
        $expectedIds = $this->canonicalIds($eligibleIds);

        if ($expectedIds === []) {
            return 0;
        }

        return DB::transaction(function () use ($expectedIds, $verificationTimestamp): int {
            $actualIds = $this->lockedEligibleIds($expectedIds);

            if ($actualIds !== $expectedIds) {
                throw new RuntimeException('Backfill eligibility changed before the update.');
            }

            $changed = DB::table('users')
                ->whereIn('id', $expectedIds)
                ->where('status', 'active')
                ->whereNull('email_verified_at')
                ->update(['email_verified_at' => $verificationTimestamp]);

            if ($changed !== count($expectedIds)) {
                throw new RuntimeException('Backfill updated an unexpected number of users.');
            }

            $audit = DB::table('audit_logs')->insert([
                'clinic_id' => null,
                'user_id' => null,
                'action' => 'legacy_email_verification_backfill',
                'auditable_type' => null,
                'auditable_id' => null,
                'module' => 'identity',
                'description' => 'Backfill administrativo de verificacion de correo heredada.',
                'old_values' => json_encode([]),
                'new_values' => json_encode([
                    'result' => 'success',
                    'users_marked_verified' => $changed,
                    'command_version' => '2A',
                ], JSON_THROW_ON_ERROR),
                'ip_address' => null,
                'user_agent' => null,
                'created_at' => $verificationTimestamp,
            ]);

            if (! $audit) {
                throw new RuntimeException('Backfill audit logging failed.');
            }

            return $changed;
        });
    }

    /**
     * Recalculate eligibility from rows locked for the final transaction.
     *
     * @param  array<int, int>  $expectedIds
     * @return array<int, int>
     */
    private function lockedEligibleIds(array $expectedIds): array
    {
        $users = DB::table('users')
            ->whereIn('id', $expectedIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'status', 'email_verified_at']);

        $lockedIds = $this->canonicalIds($users->pluck('id')->all());

        if ($lockedIds !== $expectedIds || $users->contains(
            fn (object $user): bool => $user->status !== 'active' || $user->email_verified_at !== null,
        )) {
            throw new RuntimeException('Backfill users are no longer eligible for verification.');
        }

        $memberships = DB::table('clinic_user')
            ->whereIn('user_id', $expectedIds)
            ->lockForUpdate()
            ->get(['user_id', 'clinic_id', 'role_id', 'membership_status']);

        $assignments = DB::table('model_has_roles')
            ->where('model_type', User::class)
            ->whereIn('model_id', $expectedIds)
            ->lockForUpdate()
            ->get(['model_id', 'role_id']);

        $roleIds = $this->canonicalIds(
            $memberships->pluck('role_id')
                ->filter(static fn (mixed $roleId): bool => $roleId !== null)
                ->merge($assignments->pluck('role_id'))
                ->all(),
        );
        $roles = $roleIds === []
            ? collect()
            : DB::table('roles')->whereIn('id', $roleIds)->lockForUpdate()->get(['id', 'name', 'guard_name']);

        $clinicIds = $this->canonicalIds($memberships->pluck('clinic_id')->all());
        $clinics = $clinicIds === []
            ? collect()
            : DB::table('clinics')->whereIn('id', $clinicIds)->lockForUpdate()->get(['id', 'status']);

        $rolesById = $roles->keyBy('id');
        $clinicsById = $clinics->keyBy('id');
        $clinicalIds = $memberships
            ->filter(function (object $membership) use ($rolesById, $clinicsById): bool {
                $role = $membership->role_id === null ? null : $rolesById->get($membership->role_id);
                $clinic = $clinicsById->get($membership->clinic_id);

                return $membership->membership_status === 'active'
                    && $role?->guard_name === 'web'
                    && $clinic?->status === 'active';
            })
            ->pluck('user_id');
        $superAdminIds = $assignments
            ->filter(function (object $assignment) use ($rolesById): bool {
                $role = $rolesById->get($assignment->role_id);

                return $role?->name === 'super_admin' && $role->guard_name === 'web';
            })
            ->pluck('model_id');

        return $this->canonicalIds($clinicalIds->merge($superAdminIds)->all());
    }

    /**
     * @param  array<int, int|string|null>  $ids
     * @return array<int, int>
     */
    private function canonicalIds(array $ids): array
    {
        $ids = array_map(static fn (mixed $id): int => (int) $id, array_filter($ids, static fn (mixed $id): bool => $id !== null));
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }
}
