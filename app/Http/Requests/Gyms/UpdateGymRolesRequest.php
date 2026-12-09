<?php

namespace App\Http\Requests\Gyms;

use App\Models\Gym;
use App\Services\Access\GymRoleEditorAccess;
use App\Support\Access\GymRoleTemplate;
use Illuminate\Foundation\Http\FormRequest;

class UpdateGymRolesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $gym = $this->route('gym');
        if (! $gym instanceof Gym) {
            return false;
        }
        app(GymRoleEditorAccess::class)->forGym($this->user(), $gym->id);

        return true;
    }

    public function rules(): array
    {
        return [
            'draft_uuid' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:1'],
            'roles' => ['present', 'array:'.implode(',', GymRoleTemplate::ROLES)],
            'roles.*' => ['array', 'list'], 'roles.*.*' => ['required', 'string', 'max:100'],
        ];
    }
}
