<?php

namespace App\Http\Requests\MobileProfile;

use App\Rules\PersonPhone;
use App\Services\MembershipSales\ContactNotePhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMobileProfileRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $phone = $this->input('phone');
        if (is_string($phone) && $phone !== '' && ContactNotePhone::isValidPersonPhone($phone)) {
            $this->merge(['phone' => ContactNotePhone::canonical($phone)]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'surname' => ['nullable', 'string', 'max:255'],
            'phone' => [
                'sometimes',
                'required',
                'string',
                'max:50',
                new PersonPhone,
                Rule::unique('people', 'phone')->ignore($this->user()->id),
            ],
            'birth_date' => ['nullable', 'date'],
            'gender' => ['nullable', Rule::in(['male', 'female'])],
        ];
    }
}
