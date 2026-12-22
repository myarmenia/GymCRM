<?php

namespace App\Services\Access;

use App\Models\EntryCode;
use App\Models\Gym;
use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class EntryControlAccessService
{
    public const CODE_PERMISSIONS = ['view' => 'entry.codes.view', 'create' => 'entry.codes.create',
        'update' => 'entry.codes.update', 'delete' => 'entry.codes.delete'];

    public function capabilities(?User $actor = null, ?int $gymId = null): array
    {
        $actor ??= auth()->user();
        if ($actor !== null && app(GymPermissionContext::class)->isPlatformOwner($actor)) {
            return array_fill_keys(array_keys(self::CODE_PERMISSIONS), $gymId === null || Gym::query()->whereKey($gymId)->exists());
        }
        $gymId ??= $actor?->gym_id;

        $gym = $gymId === null ? null : Gym::query()->find($gymId);
        $decisions = app(AccessService::class)->decisions($actor, [...array_values(self::CODE_PERMISSIONS), 'entry.codes.manage'], $gym);
        // Old publications used a single grant. Explicitly reviewing the split ends this fallback.
        if (config('permission.teams') && $gym !== null && $decisions['entry.codes.manage']) {
            try {
                $published = app(GymRolePublicationService::class)->snapshot(DB::connection(), $gym->uuid);
                if ($published !== null && array_intersect(array_values(self::CODE_PERMISSIONS), $published['permission_scope']) === []) {
                    return array_fill_keys(array_keys(self::CODE_PERMISSIONS), true);
                }
            } catch (\RuntimeException|\InvalidArgumentException) {
                return array_fill_keys(array_keys(self::CODE_PERMISSIONS), false);
            }
        }

        return array_map(fn ($permission) => $decisions[$permission], self::CODE_PERMISSIONS);
    }

    public function allowsCodes(?User $actor = null, ?int $gymId = null, string $action = 'view'): bool
    {
        return $this->capabilities($actor, $gymId)[$action] ?? false;
    }

    public function authorizeCodes(?int $gymId = null, string $action = 'view'): void
    {
        if (config('permission.teams')) abort_unless($this->allowsCodes(gymId: $gymId, action: $action), 403);
    }

    public function code(int $id, string $action = 'view'): EntryCode
    {
        $code = EntryCode::query()->findOrFail($id);
        $this->authorizeCodes((int) $code->gym_id, $action);

        return $code;
    }

    /** Card pickers remain available to authorized staff/customer forms. */
    public function authorizeLookup(int $gymId, ?int $currentId = null): void
    {
        if (! config('permission.teams') || $this->allowsCodes(gymId: $gymId)) return;
        $actor = auth()->user();
        $gym = Gym::query()->findOrFail($gymId);
        $decisions = app(AccessService::class)->decisions($actor,
            ['staff.create', 'staff.update', 'members.create', 'members.update'], $gym);
        abort_unless(in_array(true, $decisions, true), 403);
        if ($currentId === null) return;
        $code = EntryCode::query()->findOrFail($currentId);
        abort_unless((int) $code->gym_id === $gymId, 403);
        if (! $code->activation) return;
        foreach ($code->entryPermissions()->with('relation')->get() as $assignment) {
            $target = $assignment->relation;
            if ($target instanceof User && app(\App\Services\Users\ScopedStaffRoleService::class)->can($actor, 'staff.update', $target)) return;
            if ($target instanceof Person && app(\App\Services\People\MemberAccessService::class)->capabilities($actor, $target)['update']) return;
        }
        abort(403);
    }
}
