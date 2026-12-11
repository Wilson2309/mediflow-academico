<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Spatie\Permission\Models\Role;

class ClinicMembership extends Pivot
{
    protected $table = 'clinic_user';

    public $incrementing = true;

    public $timestamps = true;

    protected $fillable = [
        'role_id',
        'membership_status',
    ];

    protected function casts(): array
    {
        return [
            'role_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function isActive(): bool
    {
        return $this->membership_status === 'active';
    }

    public function isPending(): bool
    {
        return $this->membership_status === 'pending';
    }

    public function isInactive(): bool
    {
        return $this->membership_status === 'inactive';
    }
}
