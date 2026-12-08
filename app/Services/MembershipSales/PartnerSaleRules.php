<?php

namespace App\Services\MembershipSales;

use App\Models\Partner;
use App\Models\PaymentMethod;
use Illuminate\Validation\ValidationException;

class PartnerSaleRules
{
    public function validate(array $data, int $gymId, float $total): ?int
    {
        if (empty($data['partner_id'])) {
            return null;
        }

        $partner = Partner::query()->where('gym_id', $gymId)->where('status', true)
            ->lockForUpdate()->find($data['partner_id']);
        if (! $partner) {
            throw ValidationException::withMessages(['partner_id' => __('partner_sales.partner_unavailable')]);
        }

        $method = PaymentMethod::find($data['payment_method_id'] ?? null);
        if ($method?->slug !== 'transfer') {
            throw ValidationException::withMessages(['partner_id' => __('partner_sales.transfer_required')]);
        }

        if (! empty($data['stay_debt']) || ! empty($data['is_partial_payment'])
            || empty($data['is_full_payment']) || round($total, 2) <= 0) {
            throw ValidationException::withMessages(['partner_id' => __('partner_sales.full_payment_required')]);
        }

        foreach (['amount', 'payment_amount'] as $field) {
            if (isset($data[$field]) && abs(round((float) $data[$field], 2) - round($total, 2)) > 0.001) {
                throw ValidationException::withMessages(['amount' => __('partner_sales.full_payment_required')]);
            }
        }

        return (int) $partner->id;
    }
}

