<?php

namespace App\Http\Requests\People;

use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;

class StorePersonVisitRequest extends FormRequest
{
    public function authorize(): bool
    {
        app(\App\Services\People\PersonService::class)->authorizeMember('members.visits.record', (int) $this->route('id'));
        return true;
    }

    public function rules(): array
    {
        return [
            'action' => ['required', 'in:entry'],
            'membership_id' => ['nullable', 'integer', 'exists:person_memberships,id'],
            'manual_datetime' => [
                'bail',
                'required',
                'date_format:Y-m-d\TH:i',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (Carbon::createFromFormat('Y-m-d\TH:i', $value, 'Asia/Yerevan')
                        ->startOfMinute()->greaterThan(Carbon::now('Asia/Yerevan'))) {
                        $fail(__('backend_messages.manual_entry_future_time'));
                    }
                },
            ],
        ];
    }
}
