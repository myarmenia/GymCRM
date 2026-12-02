<?php

namespace App\Http\Requests\MembershipSales;

use App\Services\Hdm\HdmCardPaymentService;
use Illuminate\Foundation\Http\FormRequest;

class ResolveCardPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return HdmCardPaymentService::canResolve($this->user());
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reason'))) {
            $this->merge(['reason' => trim($this->input('reason'))]);
        }
    }

    public function rules(): array
    {
        return [
            'outcome' => ['required', 'in:charged,not_charged,refunded_externally'],
            'evidence_source' => ['nullable', 'in:terminal,acquirer,bank'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'confirmed' => ['required', 'accepted'],
        ];
    }
}
