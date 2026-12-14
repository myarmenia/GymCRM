<?php

namespace App\Http\Requests\People;

use App\Models\Person;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UpdatePersonRequest extends FormRequest
{
    public function authorize(): bool
    {
        app(\App\Services\People\PersonService::class)->authorizeMember('members.update', (int) $this->route('id'));
        return true;
    }

    public function rules(): array
    {
        $personId = $this->route('id');
        $currentEntryCodeId = DB::table('entry_permissions')
            ->where('relation_type', Person::class)
            ->where('relation_id', $personId)
            ->whereNull('deleted_at')
            ->when(config('permission.teams') && ! $this->user()->hasRole('owner'), fn ($q) => $q->whereIn('entry_code_id',
                DB::table('entry_codes')->where('gym_id', $this->user()->gym_id)->select('id')))
            ->latest('id')
            ->value('entry_code_id');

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
                Rule::unique('people', 'phone')->ignore($personId),
            ],
            'type' => 'sometimes|required|in:visitor,guest,newcomer',
            'entry_code_id' => [
                'nullable',
                Rule::exists('entry_codes', 'id')->where(function ($query) use ($currentEntryCodeId): void {
                    $query
                        ->where('status', true)
                        ->where(function ($available) use ($currentEntryCodeId): void {
                            $available->where('activation', false);
                            if ($currentEntryCodeId !== null) {
                                $available->orWhere('id', $currentEntryCodeId);
                            }
                        });

                    if ($this->user()?->gym_id && (config('permission.teams') || ! $this->user()->hasRole('manager'))) {
                        $query->where('gym_id', $this->user()->gym_id);
                    }
                }),
            ],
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
