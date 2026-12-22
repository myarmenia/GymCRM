<?php

namespace App\Models;

use App\Traits\HasUuidAndVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GymModule extends Model
{
    use HasUuidAndVersion;

    protected $fillable = ['gym_id', 'module_key', 'enabled'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'version' => 'integer'];
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }
}
