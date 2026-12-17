<?php

namespace App\Services\Access;

use App\Events\GymRoleDraftChanged;
use App\Events\GymRolePublicationChanged;
use App\Models\Gym;
use App\Models\GymRoleDraft;
use App\Models\User;
use App\Services\Audit\ActivityLogService;
use App\Services\Gyms\GymModuleService;
use App\Support\Access\AccessCatalog;
use App\Support\Access\GymRoleDraftSnapshot;
use App\Support\Access\GymRoleTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Legacy saves remain inactive; reviewed scoped saves publish in the same transaction. */
class GymRoleDraftService
{
    public const EDITOR_MODULES = ['staff', 'partners', 'members', 'memberships', 'visitor_services', 'trainers', 'schedules', 'entry_reports', 'contact_notes', 'trainer_occupancy', 'discounts', 'entry_control', 'audit', 'inventory', 'finance', 'salaries', 'sales_reports', 'salary_reports', 'partner_reports', 'synchronization'];

    public function __construct(
        private readonly GymRoleTemplate $template,
        private readonly AccessCatalog $catalog,
        private readonly ActivityLogService $activityLogs,
        private readonly GymRoleDraftSnapshot $snapshots,
        private readonly GymRoleEditorAccess $editorAccess,
        private readonly GymModuleService $modules,
    ) {}

    public function find(User $actor, int $gymId): ?GymRoleDraft
    {
        $this->authorize($actor, $gymId);
        Gym::query()->findOrFail($gymId);

        return GymRoleDraft::query()->where('gym_id', $gymId)->first();
    }

    public function initialize(User $actor, int $gymId): GymRoleDraft
    {
        $this->editorAccess->forInitialization($actor, $gymId);

        return DB::transaction(function () use ($actor, $gymId): GymRoleDraft {
            $gym = Gym::query()->lockForUpdate()->findOrFail($gymId);
            $current = $this->editorAccess->forInitialization($actor, $gymId);
            $draft = GymRoleDraft::query()->where('gym_id', $gymId)->lockForUpdate()->first();
            if ($draft !== null) {
                if (config('permission.teams') && ! DB::table('gym_role_publications')->where('gym_id', $gymId)->exists()) {
                    $this->publishInitial((string) $gym->uuid);
                }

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
                    'template_version' => $draft->template_version, 'runtime_access_changed' => (bool) config('permission.teams')],
                gymId: $gymId, userId: $current->id,
            );
            event(new GymRoleDraftChanged((string) $gym->uuid));
            if (config('permission.teams')) {
                $this->publishInitial((string) $gym->uuid);
            }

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
            $editorRoles = $this->editorConfiguration($before, $gymId)['roles'];
            $availability = $this->moduleAvailability($gymId);
            $reviewed = $this->reviewScope($before, $changes, $gymId);
            $roles = $reviewed['roles'];
            if ($draft->guard_name !== 'web' || ! is_array($roles) || isset($roles['owner'])
                || ! is_array($draft->permission_scope) || ! array_is_list($draft->permission_scope)) {
                throw new LogicException('Invalid stored gym-role draft; review before editing.');
            }
            $audit = [];
            if ($reviewed['permission_scope'] !== $before['permission_scope']) {
                $audit[] = ['field' => 'role_draft.scope',
                    'old' => ['modules' => $before['modules'], 'permissions' => $before['permission_scope']],
                    'new' => ['modules' => $reviewed['modules'], 'permissions' => $reviewed['permission_scope']]];
            }
            foreach ($changes as $role => $permissions) {
                if (! is_string($role) || $role === 'owner' || ! isset($roles[$role])
                    || ! is_array($permissions) || ! array_is_list($permissions)) {
                    throw ValidationException::withMessages(['roles' => __('gym_roles.invalid_roles')]);
                }
                foreach ($permissions as $permission) {
                    $module = is_string($permission) ? $this->catalog->moduleForPermission($permission) : null;
                    if ($module === null || $this->catalog->module($module)['assignment_scope'] !== 'gym'
                        || ! in_array($permission, $reviewed['permission_scope'], true)) {
                        throw ValidationException::withMessages(['roles.'.$role => __('gym_roles.invalid_permissions')]);
                    }
                }
                if (count($permissions) !== count(array_unique($permissions))) {
                    throw ValidationException::withMessages(['roles.'.$role => __('gym_roles.invalid_permissions')]);
                }
                $previous = $editorRoles[$role]['permissions'];
                $changed = [...array_diff($previous, $permissions), ...array_diff($permissions, $previous)];
                foreach ($changed as $permission) {
                    $module = $this->catalog->moduleForPermission($permission);
                    if (! ($availability[$module]['enabled'] ?? false)) {
                        throw ValidationException::withMessages(['roles.'.$role => __('gym_roles.module_disabled', [
                            'module' => __('gym_modules.modules.'.$module),
                        ])]);
                    }
                }
                sort($permissions, SORT_STRING);
                if ($roles[$role]['permissions'] !== $permissions) {
                    $roles[$role]['permissions'] = $permissions;
                }
            }
            foreach ($roles as $name => $definition) {
                if ($before['roles'][$name]['permissions'] !== $definition['permissions']) {
                    $audit[] = ['field' => 'role_draft.roles.'.$name.'.permissions',
                        'old' => $before['roles'][$name]['permissions'], 'new' => $definition['permissions']];
                }
            }
            if ($audit !== []) {
                $draft->forceFill(['roles' => $roles, 'modules' => $reviewed['modules'],
                    'permission_scope' => $reviewed['permission_scope'], 'version' => $draft->version + 1]);
                $draft->forceFill(['revision_history' => $this->snapshots->nextHistory(
                    $before, (object) $draft->getAttributes(),
                )])->save();
                $this->activityLogs->log(
                    action: 'gym.role_draft_updated', message: 'Gym-role draft permissions updated.', entity: $gym,
                    changes: $audit, meta: ['draft_uuid' => $draft->uuid, 'version' => $draft->version,
                        'runtime_access_changed' => (bool) config('permission.teams')], gymId: $gymId, userId: $current->id,
                );
                event(new GymRoleDraftChanged((string) $gym->uuid));
            }
            if (config('permission.teams')) {
                $publication = app(GymRolePublicationService::class)->publishReviewed((string) $gym->uuid);
                if ($publication['status'] !== 'unchanged') {
                    event(new GymRolePublicationChanged((string) $gym->uuid));
                }
            }

            return $draft;
        }, 3);
    }

    /** Module settings and dependencies are read afresh under the gym lock on save. */
    public function moduleAvailability(int $gymId): array
    {
        $states = config('permission.teams') ? $this->modules->statesForGym($gymId) : [];
        $result = [];
        foreach ($this->catalog->modules() as $key => $module) {
            if ($module['assignment_scope'] !== 'gym') continue;
            $blocked = config('permission.teams') ? array_values(array_filter(
                [$key, ...$this->catalog->dependenciesFor($key)], fn ($required) => ! ($states[$required] ?? false),
            )) : [];
            $result[$key] = ['enabled' => $blocked === [], 'blockedBy' => $blocked];
        }

        return $result;
    }

    /** Read-only editor projection; stored drafts change only after an explicit permission edit. */
    public function editorConfiguration(array $configuration, ?int $gymId = null): array
    {
        $scope = array_values(array_unique([...$configuration['permission_scope'], ...array_merge(...array_map(
            fn ($module) => $this->catalog->permissions($module), self::EDITOR_MODULES,
        ))]));
        $published = null;
        $added = array_diff($scope, $configuration['permission_scope']);
        if ($added !== [] && config('permission.teams') && $gymId !== null) {
            $gym = Gym::query()->findOrFail($gymId);
            $published = app(GymRolePublicationService::class)->snapshot(DB::connection(), $gym->uuid);
            foreach ($configuration['roles'] as $name => &$definition) {
                $definition['permissions'] = array_values(array_unique([...$definition['permissions'],
                    ...array_intersect($published['roles'][$name]['permissions'] ?? [], $added)]));
                sort($definition['permissions'], SORT_STRING);
            }
            unset($definition);
        }
        if (! in_array('members.profile.view', $configuration['permission_scope'], true)
            && ! in_array('members.profile.view', $published['permission_scope'] ?? [], true)) {
            foreach ($configuration['roles'] as &$definition) {
                if (in_array('members.view', $definition['permissions'], true)) {
                    $definition['permissions'] = array_values(array_unique([...$definition['permissions'], 'members.profile.view']));
                    sort($definition['permissions'], SORT_STRING);
                }
            }
            unset($definition);
        }
        if (array_intersect(array_values(EntryControlAccessService::CODE_PERMISSIONS), $configuration['permission_scope']) === []
            && array_intersect(array_values(EntryControlAccessService::CODE_PERMISSIONS), $published['permission_scope'] ?? []) === []) {
            foreach ($configuration['roles'] as &$definition) {
                if (in_array('entry.codes.manage', $definition['permissions'], true)) {
                    $definition['permissions'] = array_values(array_unique([...$definition['permissions'],
                        ...array_values(EntryControlAccessService::CODE_PERMISSIONS)]));
                    sort($definition['permissions'], SORT_STRING);
                }
            }
            unset($definition);
        }
        $configuration['permission_scope'] = $scope;
        sort($configuration['permission_scope'], SORT_STRING);

        return $configuration;
    }

    /** Expand a whole reviewed module only when the submitted role list touches it. */
    private function reviewScope(array $before, array $changes, int $gymId): array
    {
        $editor = $this->editorConfiguration($before, $gymId);
        $added = [];
        $modules = $before['modules'];
        foreach (self::EDITOR_MODULES as $module) {
            $permissions = array_diff($this->catalog->permissions($module), $before['permission_scope']);
            if ($permissions === []) {
                continue;
            }
            foreach ($changes as $role => $selected) {
                if (! isset($editor['roles'][$role]) || ! is_array($selected) || ! array_is_list($selected)
                    || collect($selected)->contains(fn ($value) => ! is_string($value))) {
                    continue;
                }
                if (array_intersect($permissions, $selected) !== []
                    || array_diff(array_intersect($editor['roles'][$role]['permissions'], $permissions), $selected) !== []) {
                    $added = [...$added, ...$permissions];
                    $modules[] = $module;
                    break;
                }
            }
        }
        if ($added === []) {
            return $before;
        }
        $result = $before;
        $result['modules'] = array_values(array_unique($modules));
        $result['permission_scope'] = array_values(array_unique([...$before['permission_scope'], ...$added]));
        sort($result['modules'], SORT_STRING);
        sort($result['permission_scope'], SORT_STRING);
        foreach ($result['roles'] as $name => &$definition) {
            $definition['permissions'] = array_values(array_unique([...$definition['permissions'],
                ...array_intersect($editor['roles'][$name]['permissions'], $added)]));
            sort($definition['permissions'], SORT_STRING);
        }
        unset($definition);

        return $result;
    }

    private function authorize(User $actor, int $gymId): User
    {
        return $this->editorAccess->forGym($actor, $gymId);
    }

    private function publishInitial(string $gymUuid): void
    {
        $publication = app(GymRolePublicationService::class)->publishReviewed($gymUuid);
        if ($publication['status'] !== 'unchanged') {
            event(new GymRolePublicationChanged($gymUuid));
        }
    }
}
