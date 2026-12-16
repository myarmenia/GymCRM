<?php

namespace App\Services\People;

use App\Models\Gym;
use App\Models\Person;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Services\Access\GymPermissionContext;
use Illuminate\Support\Facades\DB;

/** Shared member checks; UI hints use the same decisions as server actions. */
class MemberAccessService
{
    private const ACTIONS = ['view' => 'members.view', 'profile' => 'members.profile.view', 'create' => 'members.create', 'update' => 'members.update',
        'delete' => 'members.delete', 'block' => 'members.block', 'visits' => 'members.visits.record', 'notes' => 'members.notes.create'];

    public function capabilities(?User $actor, ?Person $person = null): array
    {
        $flags = $this->base($actor);
        if ($person === null) {
            return $flags;
        }
        abort_unless($person->exists && $person->getConnection()->getName() === DB::getDefaultConnection(), 403);
        $current = Person::query()->with('gyms')->findOrFail($person->id);

        return $this->forPerson($flags, $actor, $current);
    }

    /** One permission read per list; row ownership here is only a frontend hint. */
    public function decorate(iterable $people, ?User $actor): void
    {
        $flags = $this->base($actor);
        foreach ($people as $person) {
            $person->setAttribute('memberActions', $this->forPerson($flags, $actor, $person));
        }
    }

    public function authorize(?User $actor, string $permission, ?Person $person = null): void
    {
        if (! config('permission.teams')) {
            return;
        }
        $action = array_search($permission, self::ACTIONS, true);
        abort_unless($action !== false && $this->capabilities($actor, $person)[$action], 403);
    }

    private function base(?User $actor): array
    {
        $owner = $actor !== null && app(GymPermissionContext::class)->isPlatformOwner($actor);
        if ($owner) {
            $flags = array_fill_keys(array_keys(self::ACTIONS), true);
            $flags['create'] = $actor->gym_id !== null;
            return $flags;
        }
        $gym = $actor?->gym_id === null ? null : Gym::query()->find($actor->gym_id);
        $decisions = app(AccessService::class)->decisions($actor, array_values(self::ACTIONS), $gym);
        // Publications from before this split used members.view for both list and profile.
        // Once profile is reviewed explicitly, its own saved grant is authoritative.
        if (config('permission.teams') && $decisions['members.view'] && ! $decisions['members.profile.view'] && $gym !== null) {
            try {
                $published = app(\App\Services\Access\GymRolePublicationService::class)->snapshot(DB::connection(), $gym->uuid);
                $decisions['members.profile.view'] = $published !== null
                    && ! in_array('members.profile.view', $published['permission_scope'], true);
            } catch (\RuntimeException|\InvalidArgumentException) {
                $decisions['members.profile.view'] = false;
            }
        }

        if (config('permission.teams')) {
            $decisions['members.notes.create'] = app(\App\Services\Access\SectionAccessService::class)->allows('contact_notes', $actor);
        }
        return array_map(fn ($permission) => $decisions[$permission], self::ACTIONS);
    }

    private function forPerson(array $flags, ?User $actor, Person $person): array
    {
        if ($actor !== null && app(GymPermissionContext::class)->isPlatformOwner($actor)) {
            return $flags;
        }
        $gymIds = $person->gyms->modelKeys();
        if ($actor?->gym_id === null || ! in_array((int) $actor->gym_id, array_map('intval', $gymIds), true)) {
            return array_fill_keys(array_keys(self::ACTIONS), false);
        }
        // A shared global person must never be deleted on behalf of just one gym.
        if (count($gymIds) !== 1) {
            $flags['delete'] = false;
        }
        return $flags;
    }
}
