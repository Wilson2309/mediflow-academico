<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Permission\Models\Role;

class UserInvitationClinic extends Model
{
    protected $fillable = [
        'user_invitation_id',
        'clinic_id',
        'role_id',
        'pending_key',
    ];

    protected $hidden = [
        'pending_key',
    ];

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(UserInvitation::class, 'user_invitation_id');
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
