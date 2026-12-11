<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

class BranchAccess extends Pivot
{
    protected $table = 'branch_user';

    public $incrementing = false;

    public $timestamps = true;

    protected $fillable = [
        'branch_id',
        'clinic_id',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'branch_id' => 'integer',
            'clinic_id' => 'integer',
            'user_id' => 'integer',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
