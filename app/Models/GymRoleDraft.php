<?php

namespace App\Models;

use App\Traits\HasUuidAndVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Inactive configuration for the future editor, not a Spatie authorization role. */
class GymRoleDraft extends Model
{
    use HasUuidAndVersion;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'template_version' => 'integer',
            'modules' => 'array', 'permission_scope' => 'array', 'roles' => 'array', 'revision_history' => 'array'];
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }
}
