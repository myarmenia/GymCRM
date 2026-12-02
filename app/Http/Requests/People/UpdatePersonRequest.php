<?php

namespace App\Http\Requests\People;

use App\Models\EntryPermission;
use App\Models\Person;
use App\Rules\PersonPhone;
use App\Services\MembershipSales\ContactNotePhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePersonRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->filled('phone') && ContactNotePhone::isValidPersonPhone((string) $this->input('phone'))) {
            $this->merge(['phone' => ContactNotePhone::canonical($this->input('phone'))]);
        }
    }

    public function authorize(): bool
    {
        return $this->user()?->gym_id && Person::query()->whereKey($this->route('id'))
            ->whereHas('gyms', fn ($query) => $query->where('gyms.id', $this->user()->gym_id))->exists();
    }

    public function rules(): array
    {
        $personId = $this->route('id');
        $gymId = $this->user()?->gym_id;
        $currentIds = EntryPermission::query()->where('relation_type', Person::class)
            ->where('relation_id', $personId)->whereNull('deleted_at')
            ->whereHas('entryCode', fn ($query) => $query->where('gym_id', $gymId))
            ->pluck('entry_code_id');

        return [
            'name' => 'sometimes|required|string|max:255',
            'surname' => 'nullable|string|max:255',
            'image' => 'nullable|image|max:2048',
            'email' => [
                'sometimes',
                'nullable',
                'email',
                'max:255',
                Rule::unique('people', 'email')->ignore($personId),
            ],
            'password' => 'nullable|string|min:6',
            'phone' => [
                'sometimes',
                'nullable',
                'string',
                'max:50',
                new PersonPhone,
                Rule::unique('people', 'phone')->ignore($personId),
            ],
            'type' => 'sometimes|required|in:visitor,guest,newcomer',
            'entry_code_id' => ['nullable', Rule::exists('entry_codes', 'id')->where(function ($query) use ($gymId, $currentIds): void {
                $query->where('gym_id', $gymId)->where('status', true)
                    ->where(fn ($available) => $available->where('activation', false)->orWhereIn('id', $currentIds));
            })],
            'birth_date' => 'sometimes|required|date',
            'gender' => 'nullable|string|in:male,female',
            'passport_series' => 'nullable|string|max:100',
            'passport_issued_by' => 'nullable|string|max:255',
            'passport_issued_at' => 'nullable|date',
            'address' => 'nullable|string|max:500',
        ];
    }

    public function messages(): array
    {
        return [
            'phone.unique' => __('backend_messages.person_with_this_phone_number_already_exists'),
        ];
    }
}
