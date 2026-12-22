<?php

namespace App\Http\Requests\User;

use App\Models\EntryCode;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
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

        return [
            'name' => ['required', 'string', 'max:255'],
            'surname' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'regex:/^[0-9]{9,14}$/'],
            'password' => ['required', 'confirmed', 'min:8'],
            'passport_number' => ['nullable', 'string', 'max:50'],
            'passport_expire_at' => ['nullable', 'date'],
            'birth_date' => ['nullable', 'date'],
            'image' => ['nullable', 'image', 'max:2048'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', 'distinct'],
            'role_publication' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'staff_version' => ['nullable', 'integer', 'min:1'],
            'active' => ['boolean'],
            'gym_id' => [
                Rule::requiredIf(function () {
                    return in_array('owner', auth()->user()->roles->pluck('name')->toArray());
                }),
                'nullable',
                'exists:gyms,id',
            ],
            'entry_code_id' => [
                'nullable',
                'exists:entry_codes,id',
                function ($attribute, $value, $fail) {
                    $gymId = request()->input('gym_id') ?? auth()->user()->gym_id;
                    $entryCode = EntryCode::find($value);
                    if ($entryCode && $gymId && $entryCode->gym_id != $gymId) {
                        $fail(__('backend_messages.selected_entry_code_does_not_belong_this_gym'));
                    }
                },
            ],

        ];
    }

    public function messages(): array
    {
        return [
            'roles.required' => 'Please select at least one role',
        ];
    }
}
