<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatabaseUser extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    /** Requested, but the database server has not confirmed it yet. */
    public const STATUS_CREATING = 'creating';

    public const STATUS_REMOVING = 'removing';

    protected $fillable = [
        'database_id',
        'username',
        'password',
        'host',
        'privileges',
        'status',
    ];

    protected $hidden = [
        'password',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'privileges' => 'array',
        ];
    }

    public function database(): BelongsTo
    {
        return $this->belongsTo(Database::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
