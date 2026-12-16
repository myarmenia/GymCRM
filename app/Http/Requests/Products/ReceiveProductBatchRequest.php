<?php

namespace App\Http\Requests\Products;

use App\Models\InventoryProduct;
use App\Services\Access\InventoryAccessService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReceiveProductBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (config('permission.teams')) {
            $access = app(InventoryAccessService::class);

            return ($access->capabilities($this->user())['products'] ?? false)
                && InventoryProduct::query()
                    ->whereKey($this->route('id'))
                    ->where('gym_id', $access->selectionGymId())
                    ->exists();
        }

        return $this->user()?->hasAnyRole(['owner', 'admin', 'super_admin', 'sales_manager', 'manager'])
            && InventoryProduct::query()
                ->whereKey($this->route('id'))
                ->where('gym_id', $this->user()->gym_id)
                ->exists();
    }

    public function rules(): array
    {
        $product = InventoryProduct::query()->find($this->route('id'));
        $isQr = $product?->is_qr_type === true;

        return [
            'warehouse_id' => [
                'required', 'integer',
                Rule::exists('warehouse_stocks', 'warehouse_id')
                    ->where('inventory_product_id', (int) $this->route('id')),
            ],
            'quantity' => ['required', 'integer', 'min:1', 'max:30'],
            'qr_codes' => [$isQr ? 'required' : 'prohibited', 'array'],
            'qr_codes.*' => ['required', 'string', 'max:2048', 'distinct'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $product = InventoryProduct::query()->find($this->route('id'));
            if (! $product?->is_qr_type) {
                return;
            }

            $codes = $this->input('qr_codes', []);
            if (! is_array($codes) || count($codes) !== (int) $this->input('quantity')) {
                $validator->errors()->add('qr_codes', 'Scan one QR code for each item in this batch.');
            }
        });
    }
}
