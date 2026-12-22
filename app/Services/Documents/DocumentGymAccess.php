<?php

namespace App\Services\Documents;

use App\Models\Document;
use App\Models\Person;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class DocumentGymAccess
{
    public function gymFor(Model $owner, ?int $requestedGym = null): int
    {
        if (request()->has('gym_id')) {
            request()->validate(['gym_id' => ['nullable', 'integer', 'min:1']]);
        }
        $viewer = auth()->user();
        abort_unless($viewer instanceof User, 403);
        if (config('permission.teams')) {
            if ($owner instanceof Person) {
                $flags = app(\App\Services\People\MemberAccessService::class)->capabilities($viewer, $owner);
                abort_unless($flags['profile'] || $flags['update'], 403);
            } elseif ($owner instanceof User) {
                $access = app(\App\Services\Users\ScopedStaffRoleService::class);
                abort_unless($access->can($viewer, 'staff.profile.view', $owner) || $access->can($viewer, 'staff.update', $owner), 403);
            } elseif ($owner instanceof \App\Models\Partner) {
                $access = app(\App\Services\Access\AccessService::class);
                abort_unless($access->allows($viewer, 'partners.view', $owner->gym) || $access->allows($viewer, 'partners.update', $owner->gym), 403);
            } else {
                abort(403);
            }
        } else {
            abort_unless($viewer->hasAnyRole(['owner', 'manager', 'sales_manager', 'super_admin', 'admin']), 403);
        }
        $gymId = $viewer->hasRole('owner') ? ($requestedGym ?? ($owner instanceof Person ? null : (int) $owner->gym_id)) : (int) $viewer->gym_id;
        if (! $gymId) {
            throw ValidationException::withMessages(['gym_id' => __('validation.required', ['attribute' => 'gym'])]);
        }
        if (! $viewer->hasRole('owner') && $requestedGym !== null) {
            abort_unless((int) $requestedGym === (int) $gymId, 403);
        }
        if ($owner instanceof Person) {
            abort_unless($owner->gyms()->where('gyms.id', $gymId)->exists(), 403);
        } else {
            abort_unless((int) $owner->gym_id === (int) $gymId, 403);
        }

        return (int) $gymId;
    }

    public function authorizeDocument(Document $document): void
    {
        abort_unless($document->owner, 404);
        abort_unless($document->gym_id, 403);
        $this->gymFor($document->owner, (int) $document->gym_id);
    }
}
