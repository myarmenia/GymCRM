<?php

namespace App\Http\Requests\Products;

use App\Models\Warehouse;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductStoreRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $isSalesWarehouse = Warehouse::query()
            ->whereKey($this->input('warehouse_id'))
            ->where('gym_id', $this->user()?->gym_id)
            ->where('type', 'cashier')
            ->exists();

        $gymId = config('permission.teams') ? app(\App\Services\Access\InventoryAccessService::class)->selectionGymId() : null;

        return [
            'category_id' => ['required', config('permission.teams')
                ? Rule::exists('inventory_categories', 'id')->where('gym_id', $gymId)->whereNull('parent_id')->whereNull('deleted_at') : 'exists:inventory_categories,id'],
            'sub_category_id' => ['required', config('permission.teams')
                ? Rule::exists('inventory_categories', 'id')->where('gym_id', $gymId)->where('parent_id', $this->input('category_id'))->whereNull('deleted_at') : 'exists:inventory_categories,id'],
            'measurement_unit_id' => ['required', 'exists:measurement_units,id'],
            'warehouse_id' => ['required', config('permission.teams')
                ? Rule::exists('warehouses', 'id')->where('gym_id', $gymId)->whereNull('deleted_at') : 'exists:warehouses,id'],

            'name' => ['required', 'array', 'min:1'],
            'name.*' => ['required', 'string', 'max:255'],

            'description' => ['nullable', 'array'],
            'description.*' => ['nullable', 'string'],
            'sku' => [
                'required',
                'string',
                'max:255',
                Rule::unique('inventory_products', 'sku'),
            ],
            'barcode' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('inventory_products', 'barcode'),
            ],
            'adg_code' => [Rule::requiredIf($isSalesWarehouse), 'nullable', 'string', 'max:32', 'regex:/^[0-9]+(?:\.[0-9]+)?$/'],
            'default_purchase_price' => [
                'required',
                'numeric',
                'min:0',
                ...($isSalesWarehouse ? ['lt:default_sale_price'] : []),
            ],
            'default_sale_price' => [
                Rule::excludeIf(! $isSalesWarehouse),
                'required',
                'numeric',
                'min:0',
            ],
            'min_stock_alert' => [
                'required',
                'integer',
                'min:0',
                'regex:/^[0-9]+$/',
                'lt:quantity',
            ],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],

            'status' => ['required', 'boolean'],
            'is_qr_type' => ['required', 'boolean'],
            'qr_codes' => [Rule::requiredIf($isSalesWarehouse && $this->boolean('is_qr_type')), 'array'],
            'qr_codes.*' => ['required', 'string', 'max:2048', 'distinct'],

            'quantity' => [
                'required',
                'integer',
                'min:0',
                'regex:/^[0-9]+$/'
            ],
            'reserved_quantity' => ['nullable', 'integer', 'min:0', 'lte:quantity', 'regex:/^[0-9]+$/'],
            'average_cost' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $warehouseIsCashier = Warehouse::query()
                ->whereKey($this->input('warehouse_id'))
                ->where('gym_id', $this->user()?->gym_id)
                ->where('type', 'cashier')
                ->exists();
            if (! $warehouseIsCashier && $this->boolean('is_qr_type')) {
                $validator->errors()->add('is_qr_type', 'QR tracking is available only in a sales warehouse.');
            }
            if (! $this->boolean('is_qr_type')) {
                return;
            }
            if ((int) $this->input('quantity') < 1) {
                $validator->errors()->add('quantity', 'QR products need a positive quantity.');
            }
            $codes = $this->input('qr_codes', []);
            if (! is_array($codes) || count($codes) !== (int) $this->input('quantity')) {
                $validator->errors()->add('qr_codes', 'Scan one QR code for each item in the quantity.');
            }
            foreach ((array) $codes as $code) {
                if (\App\Models\InventoryProductQrCode::query()
                    ->where('code_hash', hash('sha256', trim((string) $code)))
                    ->exists()) {
                    $validator->errors()->add('qr_codes', 'A scanned QR code is already registered.');
                    break;
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'sku.required' => __('backend_messages.sku_field_required'),
            'sku.unique' => __('backend_messages.product_with_this_sku_already_exists'),
            'barcode.unique' => __('backend_messages.product_with_this_barcode_already_exists'),
        ];
    }
}
