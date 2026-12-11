<?php

namespace App\Models;

use App\Traits\HasUuidAndVersion;
use Illuminate\Database\Eloquent\Model;

class InventoryProductBatch extends Model
{
    use HasUuidAndVersion;

    protected $fillable = [
        'inventory_product_id',
        'warehouse_id',
        'quantity',
        'qr_codes',
        'received_by_uuid',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'qr_codes' => 'array',
    ];

    public function product()
    {
        return $this->belongsTo(InventoryProduct::class, 'inventory_product_id');
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }
}
