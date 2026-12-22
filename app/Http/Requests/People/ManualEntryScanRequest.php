<?php

namespace App\Http\Requests\People;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ManualEntryScanRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (config('permission.teams')) {
            $user = $this->user();
            return app(\App\Services\People\MemberAccessService::class)->capabilities($user)['visits']
                || app(\App\Services\Access\AccessService::class)->allows($user, 'staff.attendance.record', $user?->gym);
        }
        return $this->user()?->hasRole('manager') ?? false;
    }

    public function rules(): array
    {
        return [
            'entry_code' => ['required', 'string', 'max:255'],
            'direction' => ['required', Rule::in(['enter'])],
            'type' => ['required', Rule::in(['rfId'])],
        ];
    }
}
