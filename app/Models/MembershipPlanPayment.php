<?php

namespace App\Models;

use App\Traits\HasUuidAndVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class MembershipPlanPayment extends Model
{
    use HasUuidAndVersion;
    use SoftDeletes;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'is_hdm' => 'boolean',
        ];
    }

    public function scopeInReportPeriod(Builder $query, string $start, string $endExclusive): Builder
    {
        // Use the recorded transaction date, with the original payment date for legacy rows.
        $occurredAt = DB::raw("COALESCE((SELECT occurred_at FROM financial_transactions
            WHERE source_type = 'membership_plan_payment'
              AND source_id = membership_plan_payments.id
            ORDER BY id LIMIT 1), membership_plan_payments.created_at)");

        return $query->where('status', 'paid')
            ->where($occurredAt, '>=', $start)
            ->where($occurredAt, '<', $endExclusive);
    }

    public function membershipSale()
    {
        return $this->belongsTo(MembershipSale::class);
    }

    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function cardType()
    {
        return $this->belongsTo(CardType::class);
    }

    public function hdmOperations()
    {
        return $this->morphMany(HdmOperation::class, 'operationable');
    }

    public function originalPayment()
    {
        return $this->belongsTo(self::class, 'parent_payment_id');
    }

    public function refunds()
    {
        return $this->hasMany(self::class, 'parent_payment_id');
    }
}
