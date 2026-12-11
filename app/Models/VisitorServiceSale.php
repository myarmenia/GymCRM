<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Traits\HasUuidAndVersion;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class VisitorServiceSale extends Model
{
    use HasUuidAndVersion;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_hdm' => 'boolean',
            'starts_on' => 'date:Y-m-d',
            'ends_on' => 'date:Y-m-d',
        ];
    }

    public function service()
    {
        return $this->belongsTo(VisitorService::class, 'visitor_service_id');
    }

    public function person()
    {
        return $this->belongsTo(Person::class);
    }

    public function hdmOperations()
    {
        return $this->morphMany(HdmOperation::class, 'operationable');
    }

    public function uses()
    {
        return $this->hasMany(VisitorServiceUse::class);
    }

    public function attendanceSheets(): BelongsToMany
    {
        return $this->belongsToMany(AttendanceSheet::class, 'attendance_person_service', 'visitor_service_sale_id', 'attendance_sheet_id')
            ->withTimestamps();
    }
}
