<?php

namespace App\Models;

use Database\Factories\BranchFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    /** @use HasFactory<BranchFactory> */
    use HasFactory;

    public function doctors(): BelongsToMany
    {
        return $this->belongsToMany(Doctor::class, 'doctor_branch')
            ->withPivot('clinic_id')->withTimestamps();
    }

    protected $fillable = [
        'clinic_id',
        'name',
        'status',
        'is_primary',
        'address',
        'country',
        'state',
        'city',
        'phone',
        'email',
    ];

    protected function isPrimary(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $value): bool => (bool) $value,
            set: static fn (mixed $value): ?bool => filter_var($value, FILTER_VALIDATE_BOOL) ? true : null,
        );
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'branch_user')
            ->using(BranchAccess::class)
            ->withPivot('clinic_id')
            ->withTimestamps();
    }
}
