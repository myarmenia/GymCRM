<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Traits\HasUuidAndVersion;

class VisitorServiceUse extends Model
{
    use HasUuidAndVersion;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'expires_at' => 'datetime',
            'notification_sent_at' => 'datetime',
            'expiry_modal_acknowledged_at' => 'datetime',
            'expiry_alerts_enabled' => 'boolean',
        ];
    }

    protected function versionIgnoredAttributes(): array
    {
        return ['notification_sent_at', 'expiry_modal_acknowledged_at', 'expiry_alerts_enabled'];
    }

    public function sale()
    {
        return $this->belongsTo(VisitorServiceSale::class, 'visitor_service_sale_id');
    }

    public function attendance()
    {
        return $this->belongsTo(AttendanceSheet::class);
    }
}
