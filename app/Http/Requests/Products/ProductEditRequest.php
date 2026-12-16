<?php

namespace App\Http\Requests\Products;

use App\Models\InventoryProduct;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductEditRequest extends FormRequest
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
        $product = config('permission.teams')
            ? app(\App\Services\Access\InventoryAccessService::class)->record('products', (int) $this->route('id'))
            : InventoryProduct::query()
            ->whereKey($this->route('id'))
            ->where('gym_id', $this->user()?->gym_id)
            ->firstOrFail();
        $isSalesWarehouse = $product->warehouseStocks()
            ->with('warehouse')
            ->orderBy('id')
            ->first()?->warehouse?->type === 'cashier';

        return [
            'category_id' => ['prohibited'],
            'sub_category_id' => ['prohibited'],
            'measurement_unit_id' => ['prohibited'],
            'warehouse_id' => ['prohibited'],
            'quantity' => ['prohibited'],
            'reserved_quantity' => ['prohibited'],
            'default_purchase_price' => ['prohibited'],
            'default_sale_price' => ['prohibited'],
            'average_cost' => ['prohibited'],
            'is_qr_type' => ['prohibited'],
            'qr_codes' => ['prohibited'],

            'name' => ['required', 'array', 'min:1'],
            'name.*' => ['required', 'string', 'max:255'],

            'description' => ['nullable', 'array'],
            'description.*' => ['nullable', 'string'],
            'sku' => [
                'required',
                'string',
                'max:255',
                Rule::unique('inventory_products', 'sku')->ignore($this->route('id')),
            ],
            'barcode' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('inventory_products', 'barcode')->ignore($this->route('id')),
            ],
            'adg_code' => [Rule::requiredIf($isSalesWarehouse), 'nullable', 'string', 'max:32', 'regex:/^[0-9]+(?:\.[0-9]+)?$/'],
            'min_stock_alert' => [
                'required',
                'integer',
                'min:0',
                'regex:/^[0-9]+$/',
            ],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],

            'status' => ['required', 'boolean'],

        ];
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
