<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Specialty extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'description',
        'status',
    ];

    /** Comparison key for future imports; does not rename or merge catalog entries. */
    public static function normalizeName(string $name): string
    {
        return Str::lower(Str::ascii(
            preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name)
        ));
    }

    public function doctors(): HasMany
    {
        return $this->hasMany(Doctor::class);
    }
}
