<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerInvoiceProfile extends Model
{
    protected $primaryKey = 'partner_id';

    public $incrementing = false;

    protected $fillable = ['partner_id', 'details'];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }
}
