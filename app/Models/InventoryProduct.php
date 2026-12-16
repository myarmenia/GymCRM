<?php

namespace App\Models;

use App\Traits\HasUuidAndVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class InventoryProduct extends Model
{
    use HasUuidAndVersion, SoftDeletes;

    protected $fillable = [
        'gym_id',
        'category_id',
        'sub_category_id',
        'measurement_unit_id',
        'sku',
        'barcode',
        'adg_code',
        'default_purchase_price',
        'default_sale_price',
        'min_stock_alert',
        'image',
        'status',
        'is_qr_type',
    ];

    protected $casts = [
        'default_purchase_price' => 'float',
        'default_sale_price' => 'float',
        'min_stock_alert' => 'float',
        'status' => 'boolean',
        'is_qr_type' => 'boolean',
    ];

    public function translations()
    {
        return $this->hasMany(
            InventoryProductTranslation::class,
            'inventory_product_id'
        );
    }

    public function category()
    {
        return $this->belongsTo(
            InventoryCategory::class,
            'category_id'
        );
    }

    public function measurementUnit()
    {
        return $this->belongsTo(
            MeasurementUnit::class,
            'measurement_unit_id'
        );
    }

    public function subCategory()
    {
        return $this->belongsTo(InventoryCategory::class, 'sub_category_id');
    }

    public function warehouseStocks()
    {
        return $this->hasMany(WarehouseStock::class, 'inventory_product_id');
    }

    public function qrCodes()
    {
        return $this->hasMany(InventoryProductQrCode::class, 'inventory_product_id');
    }

    public function batches()
    {
        return $this->hasMany(InventoryProductBatch::class, 'inventory_product_id');
    }

    public function consumptions()
    {
        return $this->hasMany(ProductConsumption::class, 'product_id');
    }
}
