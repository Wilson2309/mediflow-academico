<?php

namespace App\Models;

use App\Notifications\MediFlowVerifyEmail;
use App\Services\AuditLogger;
use App\Services\IdentitySessionService;
use App\Support\Identity\EmailNormalizer;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['clinic_id', 'current_clinic_id', 'current_branch_id', 'name', 'email', 'phone', 'password', 'status'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    public function hasMfaEnabled(): bool
    {
        return $this->two_factor_secret !== null
            && $this->two_factor_confirmed_at !== null;
    }

    public function hasPendingMfaEnrollment(): bool
    {
        return $this->two_factor_secret !== null
            && $this->two_factor_confirmed_at === null;
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new MediFlowVerifyEmail);
    }

    protected function email(): Attribute
    {
        return Attribute::make(
            set: static fn (mixed $value): string => EmailNormalizer::normalize($value),
        );
    }

    protected static function booted(): void
    {
        static::updated(function (self $user): void {
            if (! $user->wasChanged('status') || $user->status !== 'inactive') {
                return;
            }

            $sessions = app(IdentitySessionService::class)->revokeAllSessions($user);
            app(IdentitySessionService::class)->rotateRememberToken($user);

            AuditLogger::log('identity.user_deactivated', 'identity', $user, [], [
                'sessions_revoked' => $sessions,
                'reason' => 'global_status_inactive',
            ], 'Cuenta inactivada.');
        });
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function doctors(): HasMany
    {
        return $this->hasMany(Doctor::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    /** Many-to-many: all clinics this user has access to */
    public function clinics(): BelongsToMany
    {
        return $this->belongsToMany(Clinic::class, 'clinic_user')
            ->using(ClinicMembership::class)
            ->withPivot(['role_id', 'membership_status'])
            ->withTimestamps();
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(ClinicMembership::class);
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_user')
            ->using(BranchAccess::class)
            ->withPivot('clinic_id')
            ->withTimestamps();
    }

    /** The clinic the user is currently viewing */
    public function currentClinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class, 'current_clinic_id');
    }

    public function currentBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'current_branch_id');
    }

    public function resolvedClinic(): ?Clinic
    {
        if (! $this->exists) {
            return null;
        }

        if ($this->current_clinic_id) {
            $clinic = $this->clinics()
                ->whereKey($this->current_clinic_id)
                ->wherePivot('membership_status', 'active')
                ->where('clinics.status', 'active')
                ->first();

            if ($clinic) {
                return $clinic;
            }

            $this->forceFill([
                'current_clinic_id' => null,
                'current_branch_id' => null,
            ])->saveQuietly();
            $this->current_clinic_id = null;
            $this->current_branch_id = null;
        }

        $clinic = $this->clinics()
            ->wherePivot('membership_status', 'active')
            ->where('clinics.status', 'active')
            ->orderBy('clinics.id')
            ->first();

        if ($clinic) {
            $updates = [
                'current_clinic_id' => $clinic->id,
                'current_branch_id' => null,
            ];

            if (! $this->clinic_id) {
                $updates['clinic_id'] = $clinic->id;
            }

            $this->forceFill($updates)->saveQuietly();
            $this->forceFill($updates);
        }

        return $clinic;
    }

    public function activeClinic(): ?Clinic
    {
        $clinic = $this->resolvedClinic();

        return $clinic?->status === 'active' ? $clinic : null;
    }

    /** Resolve the active clinic_id from the validated clinic_user assignment. */
    public function activeClinicId(): ?int
    {
        return $this->activeClinic()?->id;
    }
}
