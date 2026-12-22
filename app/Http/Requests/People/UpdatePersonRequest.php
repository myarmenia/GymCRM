<?php

namespace App\Http\Requests\People;

use App\Models\EntryPermission;
use App\Models\Person;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePersonRequest extends FormRequest
{
    public function authorize(): bool
    {
        app(\App\Services\People\PersonService::class)->authorizeMember('members.update', (int) $this->route('id'));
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
            'image' => 'nullable|image|max:2048',
            'type' => ['sometimes', 'required', Rule::in(['visitor', 'guest', 'newcomer'])],
            'entry_code_id' => ['nullable', Rule::exists('entry_codes', 'id')->where(function ($query) use ($gymId, $currentIds): void {
                $query->where('gym_id', $gymId)->where('status', true)
                    ->where(fn ($available) => $available->where('activation', false)->orWhereIn('id', $currentIds));
            })],
        ];
    }
}
