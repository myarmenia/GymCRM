<?php

namespace App\Http\Requests\User;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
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
        $userId = $this->route('id');

        return [
            'name' => ['required', 'string', 'max:255'],
            'surname' => ['required', 'string', 'max:255'],

            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($userId),
            ],

            'phone' => ['nullable', 'regex:/^[0-9]{9,14}$/'],
            'password' => ['nullable', 'confirmed', 'min:8'],
            'passport_number' => ['nullable', 'string', 'max:50'],
            'passport_expire_at' => ['nullable', 'date'],
            'birth_date' => ['nullable', 'date'],
            'image' => ['nullable', 'image', 'max:2048'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', 'distinct'],
            'role_publication' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'staff_version' => ['nullable', 'integer', 'min:1'],
            'gym_id' => ['nullable', 'exists:gyms,id'],
            'active' => ['boolean'],
            'entry_code_id' => 'nullable|exists:entry_codes,id',
        ];
    }

    public function messages(): array
    {
        return [
            'roles.required' => 'Please select at least one role',
        ];
    }
}
