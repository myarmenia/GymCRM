<?php

// app/Http/Requests/Hdm/UpdateOperationStatusRequest.php

namespace App\Http\Requests\Hdm;

use App\Models\HdmOperation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOperationStatusRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $operation = HdmOperation::find($this->input('operation_id'));
        if (! $operation) {
            return true;
        }

        $user = $this->user();
        if (config('permission.teams') && ($operation->operationable instanceof \App\Models\Purchase
            || $operation->operationable instanceof \App\Models\PurchaseRefund)) {
            $refund = $operation->operationable instanceof \App\Models\PurchaseRefund;
            $purchase = $refund ? $operation->operationable->purchase : $operation->operationable;
            $action = $refund ? 'refund' : 'sell';
            $access = app(\App\Services\Access\PurchaseAccessService::class);
            return $purchase !== null && $operation->transaction_type === ($refund ? 'refund' : 'sale')
                && $access->gymId($user, $action) === (int) $purchase->gym_id
                && (int) $operation->config?->gym_id === (int) $purchase->gym_id;
        }
        if (config('permission.teams') && $operation->operationable instanceof \App\Models\VisitorServiceSale) {
            $access = app(\App\Services\Access\VisitorServiceAccessService::class);
            $sale = $operation->operationable;
            return $access->gymId($user) === (int) $sale->gym_id
                && (int) $operation->config?->gym_id === (int) $sale->gym_id
                && $access->capabilities($user)[$operation->transaction_type === 'refund' ? 'cancel' : 'sell'];
        }
        $gymId = $operation->operationable?->membershipSale?->gym_id ?? $operation->config?->gym_id;

        return $user && ($user->hasRole('owner') || ($gymId && (int) $user->gym_id === (int) $gymId));
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'operation_id' => 'required|integer|exists:hdm_operations,id',
            'status' => 'required|in:success,failed,pending',
            'cashier_id' => ['nullable', 'integer', Rule::exists('hdm_cashiers', 'id')->where(
                'hdm_config_id', HdmOperation::find($this->input('operation_id'))?->hdm_config_id,
            )],
            'new_session_key' => 'nullable|string|max:255',
            'crn' => 'nullable|string|max:100',
            'rseq' => 'nullable|max:100',
            'response' => 'nullable|array',
            'receipt_check' => 'sometimes|boolean',
            'check_crn' => 'required_if:receipt_check,true|nullable|string|max:100',
            'check_rseq' => 'required_if:receipt_check,true|nullable|string|max:100',
        ];
    }

    /**
     * Get custom messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'operation_id.required' => 'ID операции обязателен',
            'operation_id.exists' => 'Операция не найдена',
            'status.required' => 'Статус обязателен',
            'status.in' => 'Статус должен быть success, failed или pending',
            'cashier_id.exists' => 'Кассир не найден',
        ];
    }
}
