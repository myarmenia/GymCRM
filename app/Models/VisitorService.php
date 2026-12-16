<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Traits\HasUuidAndVersion;

class VisitorService extends Model
{
    use HasUuidAndVersion;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'active' => 'boolean'];
    }

    public function category()
    {
        return $this->belongsTo(VisitorServiceCategory::class, 'visitor_service_category_id');
    }

    public function sales()
    {
        return $this->hasMany(VisitorServiceSale::class);
    }
}
