<?php

namespace App\Services\Access;

use App\Events\GymRoleDraftChanged;
use App\Models\Gym;
use App\Models\GymRoleDraft;
use App\Models\User;
use App\Services\Audit\ActivityLogService;
use App\Support\Access\AccessCatalog;
use App\Support\Access\GymRoleTemplate;
use App\Support\Access\GymRoleDraftSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Prepares independent editable copies; never grants live access. */
class GymRoleDraftService
{
    public function __construct(
        private readonly GymRoleTemplate $template,
        private readonly AccessCatalog $catalog,
        private readonly ActivityLogService $activityLogs,
        private readonly GymRoleDraftSnapshot $snapshots,
        private readonly GymRoleEditorAccess $editorAccess,
    ) {}

    public function find(User $actor, int $gymId): ?GymRoleDraft
    {
        $this->authorize($actor, $gymId);
        Gym::query()->findOrFail($gymId);

        return GymRoleDraft::query()->where('gym_id', $gymId)->first();
    }

    public function initialize(User $actor, int $gymId): GymRoleDraft
    {
        $this->authorize($actor, $gymId);

        return DB::transaction(function () use ($actor, $gymId): GymRoleDraft {
            $gym = Gym::query()->lockForUpdate()->findOrFail($gymId);
            $current = $this->authorize($actor, $gymId);
            $draft = GymRoleDraft::query()->where('gym_id', $gymId)->lockForUpdate()->first();
            if ($draft !== null) {
                return $draft; // Never reapply a template, even after its revision changes.
            }
            $template = $this->template->snapshot();
            $draft = new GymRoleDraft;
            $draft->forceFill([
                'gym_id' => $gymId, 'uuid' => (string) Str::uuid(), 'version' => 1,
                'template_key' => $template['key'], 'template_version' => $template['version'],
                'guard_name' => $template['guard_name'], 'modules' => $template['modules'],
                'permission_scope' => $template['permission_scope'], 'roles' => $template['roles'],
            ]);
            $snapshot = $this->snapshots->decode((object) $draft->getAttributes());
            $draft->forceFill(['revision_history' => $snapshot['revision_history']])->save();
            $this->activityLogs->log(
                action: 'gym.role_draft_initialized', message: 'Initial gym-role draft copied from template.',
                entity: $gym, changes: [['field' => 'role_draft.roles', 'old' => null, 'new' => $draft->roles]],
                meta: ['draft_uuid' => $draft->uuid, 'template_key' => $draft->template_key,
                    'template_version' => $draft->template_version, 'runtime_access_changed' => false],
                gymId: $gymId, userId: $current->id,
            );
            event(new GymRoleDraftChanged((string) $gym->uuid));

            return $draft;
        }, 3);
    }

    /** Role => complete permission list for that role; omitted roles keep saved settings. */
    public function updatePermissions(User $actor, int $gymId, int $expectedVersion, array $changes, ?string $expectedUuid = null): GymRoleDraft
    {
        $this->authorize($actor, $gymId);

        return DB::transaction(function () use ($actor, $gymId, $expectedVersion, $changes, $expectedUuid): GymRoleDraft {
            $gym = Gym::query()->lockForUpdate()->findOrFail($gymId);
            $current = $this->authorize($actor, $gymId);
            $draft = GymRoleDraft::query()->where('gym_id', $gymId)->lockForUpdate()->firstOrFail();
            abort_unless($expectedVersion > 0 && $draft->version === $expectedVersion, 409, 'Gym-role draft changed; reload before saving.');
            abort_if($expectedUuid !== null && $draft->uuid !== $expectedUuid, 409, 'Gym-role draft identity changed; reload before saving.');
            $before = $this->snapshots->decode((object) $draft->getAttributes());
            $roles = $draft->roles;
            if ($draft->guard_name !== 'web' || ! is_array($roles) || isset($roles['owner'])
                || ! is_array($draft->permission_scope) || ! array_is_list($draft->permission_scope)) {
                throw new LogicException('Invalid stored gym-role draft; review before editing.');
            }
            $audit = [];
            foreach ($changes as $role => $permissions) {
                if (! is_string($role) || $role === 'owner' || ! isset($roles[$role])
                    || ! is_array($permissions) || ! array_is_list($permissions)) {
                    throw ValidationException::withMessages(['roles' => __('gym_roles.invalid_roles')]);
                }
                foreach ($permissions as $permission) {
                    $module = is_string($permission) ? $this->catalog->moduleForPermission($permission) : null;
                    if ($module === null || $this->catalog->module($module)['assignment_scope'] !== 'gym'
                        || ! in_array($permission, $draft->permission_scope, true)) {
                        throw ValidationException::withMessages(['roles.'.$role => __('gym_roles.invalid_permissions')]);
                    }
                }
                if (count($permissions) !== count(array_unique($permissions))) {
                    throw ValidationException::withMessages(['roles.'.$role => __('gym_roles.invalid_permissions')]);
                }
                sort($permissions, SORT_STRING);
                if ($roles[$role]['permissions'] !== $permissions) {
                    $audit[] = ['field' => 'role_draft.roles.'.$role.'.permissions',
                        'old' => $roles[$role]['permissions'], 'new' => $permissions];
                    $roles[$role]['permissions'] = $permissions;
                }
            }
            if ($audit !== []) {
                $draft->forceFill(['roles' => $roles, 'version' => $draft->version + 1]);
                $draft->forceFill(['revision_history' => $this->snapshots->nextHistory(
                    $before, (object) $draft->getAttributes(),
                )])->save();
                $this->activityLogs->log(
                    action: 'gym.role_draft_updated', message: 'Gym-role draft permissions updated.', entity: $gym,
                    changes: $audit, meta: ['draft_uuid' => $draft->uuid, 'version' => $draft->version,
                        'runtime_access_changed' => false], gymId: $gymId, userId: $current->id,
                );
                event(new GymRoleDraftChanged((string) $gym->uuid));
            }

            return $draft;
        }, 3);
    }

    private function authorize(User $actor, int $gymId): User
    {
        return $this->editorAccess->forGym($actor, $gymId);
    }
}
