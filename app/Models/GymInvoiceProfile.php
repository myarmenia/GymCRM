<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GymInvoiceProfile extends Model
{
    protected $primaryKey = 'gym_id';

    public $incrementing = false;

    protected $fillable = ['gym_id', 'details'];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }
}
