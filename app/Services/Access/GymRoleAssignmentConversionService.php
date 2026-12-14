<?php

namespace App\Services\Access;

use App\Models\Gym;
use App\Models\User;
use App\Support\Access\GymRoleDraftSnapshot;
use App\Support\Access\GymRolePublicationSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

/** Local offline converter. No HTTP, queue or apply-command caller. Receipts never cross databases. */
class GymRoleAssignmentConversionService
{
    private const TABLE = 'gym_role_assignment_conversions';

    public function __construct(
        private readonly GymAssignmentPlanService $assignments,
        private readonly GymRolePublicationService $publications,
        private readonly GymRolePublicationSnapshot $publicationSnapshots,
        private readonly GymRoleDraftSnapshot $drafts,
    ) {}

    public function plan(string $gymUuid, bool $rollback = false): array
    {
        return DB::transaction(fn () => $this->build($gymUuid, $rollback));
    }

    public function convert(string $gymUuid, string $expectedPlan): array
    {
        return $this->write($gymUuid, $expectedPlan, false);
    }

    public function rollback(string $gymUuid, string $expectedPlan): array
    {
        return $this->write($gymUuid, $expectedPlan, true);
    }

    private function write(string $gymUuid, string $expectedPlan, bool $rollback): array
    {
        if (! config('permission.teams') || ! app()->isDownForMaintenance()) {
            throw new RuntimeException('Employee assignment conversion/rollback requires team mode and coordinated maintenance.');
        }

        return DB::transaction(function () use ($gymUuid, $expectedPlan, $rollback): array {
            $this->assertStorage();
            $this->lock();
            $plan = $this->build($gymUuid, $rollback);
            if (! hash_equals($plan['fingerprint'], $expectedPlan)) {
                throw new RuntimeException('Employee conversion plan changed; review a fresh plan.');
            }
            if (! $plan['would_change']) {
                return ['status' => 'unchanged', 'receipt_uuid' => $plan['receipt']['uuid'] ?? null];
            }
            $changes = $plan['changes'];
            foreach ($rollback ? array_reverse($changes) : $changes as $change) {
                $from = $rollback ? $change['after'] : $change['before'];
                $to = $rollback ? $change['before'] : $change['after'];
                $count = DB::table(config('permission.table_names.model_has_roles'))
                    ->where($this->modelKey(), $change['user_id'])->where('model_type', $plan['before']['morph'])
                    ->where($this->roleKey(), $from['role_id'])->where('team_id', $from['team_id'])
                    ->update([$this->roleKey() => $to['role_id'], 'team_id' => $to['team_id']]);
                if ($count !== 1) {
                    throw new RuntimeException('Employee assignment changed during conversion; no partial result is retained.');
                }
            }
            $observed = $this->capture($this->assignments->plan($gymUuid), array_column($plan['before']['roles'], 'id'));
            $expected = $rollback ? $plan['before'] : $plan['after'];
            if ($this->hash($observed) !== $this->hash($expected)) {
                throw new RuntimeException('Converted assignments do not match the reviewed result; rolling back the operation.');
            }
            $receipt = $rollback ? [...$plan['receipt'], 'state' => 'rolled_back', 'version' => 2] : [
                'schema' => 'gym_role_assignment_conversion_v1', 'uuid' => (string) Str::uuid(), 'version' => 1,
                'state' => 'converted', 'gym_id' => $plan['before']['gym']['id'], 'gym_uuid' => $gymUuid,
                'source_plan' => $expectedPlan, 'before' => $plan['before'], 'after' => $plan['after'], 'changes' => $changes,
            ];
            $payload = ['uuid' => $receipt['uuid'], 'version' => $receipt['version'], 'state' => $receipt['state'],
                'fingerprint' => $this->hash($receipt), 'payload' => json_encode($receipt, JSON_THROW_ON_ERROR), 'updated_at' => now()];
            if ($rollback) {
                DB::table(self::TABLE)->where('gym_id', $receipt['gym_id'])->update($payload);
            } else {
                DB::table(self::TABLE)->insert(['gym_id' => $receipt['gym_id'], 'created_at' => now(), ...$payload]);
            }
            DB::table('activity_logs')->insert([
                'gym_id' => $receipt['gym_id'], 'user_id' => null, 'loggable_type' => Gym::class, 'loggable_id' => $receipt['gym_id'],
                'action' => $rollback ? 'gym.role_assignments_rolled_back' : 'gym.role_assignments_converted',
                'message' => $rollback ? 'Reviewed employee role assignments restored from the local conversion receipt.' : 'Employee assignments converted to published gym roles.',
                'changes' => json_encode([['field' => 'employee_role_assignments',
                    'old' => array_map(fn ($change) => ['user_id' => $change['user_id'], ...$change[$rollback ? 'after' : 'before']], $changes),
                    'new' => array_map(fn ($change) => ['user_id' => $change['user_id'], ...$change[$rollback ? 'before' : 'after']], $changes),
                ]], JSON_THROW_ON_ERROR),
                'meta' => json_encode(['system_transfer' => true, 'actor_is_owner' => false, 'receipt_uuid' => $receipt['uuid'],
                    'receipt_version' => $receipt['version'], 'plan_fingerprint' => $expectedPlan, 'publication' => $receipt['before']['publication']], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::afterCommit(function (): void {
                if (app()->resolved(PermissionRegistrar::class)) {
                    app(PermissionRegistrar::class)->forgetWildcardPermissionIndex();
                }
            });

            return ['status' => $rollback ? 'rolled_back' : 'converted', 'receipt_uuid' => $receipt['uuid'], 'assignments_changed' => count($changes)];
        }, 3);
    }

    private function build(string $gymUuid, bool $rollback): array
    {
        $this->assertStorage();
        $publication = $this->publications->snapshot(DB::connection(), $gymUuid);
        if ($publication === null) {
            throw new RuntimeException('Publish reviewed gym role definitions before planning employee conversion.');
        }
        $report = $this->assignments->plan($gymUuid);
        if (! $report['mapping_ready']) {
            throw new RuntimeException('Employee assignment blockers or missing targets require review before conversion.');
        }
        $draft = $this->drafts->decode(DB::table('gym_role_drafts')->where('gym_id', $report['gym_id'])->sole());
        if ($publication['draft']['uuid'] !== $draft['uuid'] || $publication['draft']['version'] !== $draft['version']
            || $publication['draft']['fingerprint'] !== $this->drafts->fingerprint($draft)) {
            throw new RuntimeException('Conversion requires the exact reviewed draft to be published first.');
        }
        $row = DB::table(self::TABLE)->where('gym_id', $report['gym_id'])->first();
        $receipt = $row === null ? null : $this->receipt($row, $gymUuid);
        if ($receipt === null && $rollback) {
            throw new RuntimeException('No local employee conversion receipt exists for rollback.');
        }
        $roleIds = $receipt === null ? array_values(array_unique(array_merge(...array_map(
            fn ($user) => array_merge(array_column($user['roles'], 'source_role_id'), array_column($user['roles'], 'target_role_id')), $report['users']
        )))) : array_column($receipt['before']['roles'], 'id');
        $current = $this->capture($report, $roleIds);
        if ($receipt !== null) {
            $expected = $receipt['state'] === 'converted' ? $receipt['after'] : $receipt['before'];
            if ($this->hash($current) !== $this->hash($expected)) {
                throw new RuntimeException('Employee conversion receipt no longer matches profiles, assignments or role definitions; explicit review is required.');
            }
            if (! $rollback && $receipt['state'] === 'rolled_back') {
                throw new RuntimeException('This conversion was already rolled back; retain its receipt and rehearse again from a restored snapshot.');
            }
            $before = $receipt['before'];
            $after = $receipt['after'];
            $changes = $receipt['changes'];
            $wouldChange = $rollback && $receipt['state'] === 'converted';
        } else {
            if ($report['summary']['already_scoped_role_assignments'] !== 0) {
                throw new RuntimeException('Untracked scoped employee assignments require review; conversion does not adopt partial migrations.');
            }
            $before = $current;
            $after = $current;
            $changes = [];
            foreach ($report['users'] as $entry) {
                foreach ($entry['roles'] as $role) {
                    if ($role['state'] !== 'would_move') {
                        continue;
                    }
                    $from = ['role_id' => $role['source_role_id'], 'team_id' => null];
                    $to = ['role_id' => $role['target_role_id'], 'team_id' => $report['gym_id']];
                    $changes[] = ['user_id' => $entry['user_id'], 'before' => $from, 'after' => $to];
                    foreach ($after['users'] as &$user) {
                        if ($user['id'] === $entry['user_id']) {
                            foreach ($user['roles'] as &$assignment) {
                                if ($assignment === $from) {
                                    $assignment = $to;
                                }
                            }
                            unset($assignment);
                            usort($user['roles'], fn ($a, $b) => $a['role_id'] <=> $b['role_id']);
                        }
                    }
                    unset($user);
                }
            }
            $wouldChange = true; // Record a reviewed empty gym too; never infer a role for an unassigned user.
        }
        $plan = ['mode' => $rollback ? 'read_only_conversion_rollback_plan' : 'read_only_conversion_plan',
            'gym_uuid' => $gymUuid, 'before' => $before, 'after' => $after, 'changes' => $changes,
            'receipt' => $receipt, 'would_change' => $wouldChange, 'cutover_ready' => false];
        $plan['fingerprint'] = $this->hash($plan);

        return $plan;
    }

    /** No names, contacts or credentials; role definitions and local numeric IDs are private review evidence. */
    private function capture(array $report, array $roleIds): array
    {
        $tables = config('permission.table_names');
        $permissionKey = config('permission.column_names.permission_pivot_key') ?: 'permission_id';
        $gym = DB::table('gyms')->where('id', $report['gym_id'])->sole();
        $publication = $this->publications->snapshot(DB::connection(), $report['gym_uuid']);
        $roles = [];
        foreach (DB::table($tables['roles'])->whereIn('id', $roleIds)->orderBy('id')->get() as $role) {
            $grants = DB::table($tables['role_has_permissions'].' as rp')->leftJoin($tables['permissions'].' as p', 'p.id', '=', 'rp.'.$permissionKey)
                ->where('rp.'.$this->roleKey(), $role->id)->orderBy('rp.'.$permissionKey)->get(['rp.'.$permissionKey.' as permission_id', 'p.name', 'p.guard_name'])
                ->map(fn ($grant) => ['permission_id' => (int) $grant->permission_id, 'name' => $grant->name, 'guard_name' => $grant->guard_name])->all();
            $roles[] = ['id' => (int) $role->id, 'name' => $role->name, 'guard_name' => $role->guard_name,
                'g_name' => $role->g_name, 'team_id' => $role->team_id === null ? null : (int) $role->team_id, 'grants' => $grants];
        }
        $users = [];
        foreach (DB::table('users')->whereIn('id', array_column($report['users'], 'user_id'))->orderBy('id')->get() as $user) {
            $pivots = DB::table($tables['model_has_roles'])->where($this->modelKey(), $user->id)->where('model_type', (new User)->getMorphClass())
                ->orderBy($this->roleKey())->get()->map(fn ($pivot) => ['role_id' => (int) $pivot->{$this->roleKey()},
                    'team_id' => $pivot->team_id === null ? null : (int) $pivot->team_id])->all();
            $users[] = ['id' => (int) $user->id, 'uuid' => $user->uuid, 'version' => (int) $user->version,
                'gym_id' => $user->gym_id === null ? null : (int) $user->gym_id, 'active' => (bool) $user->active,
                'deleted_at' => $user->deleted_at, 'roles' => $pivots];
        }

        $db = DB::connection();
        $database = $this->hash(['connection' => $db->getName(),
            'storage' => array_intersect_key($db->getConfig(), array_flip(['driver', 'host', 'port', 'unix_socket', 'database', 'prefix']))]);

        return ['database_fingerprint' => $database,
            'gym' => ['id' => (int) $gym->id, 'uuid' => $gym->uuid, 'version' => isset($gym->version) ? (int) $gym->version : null],
            'morph' => (new User)->getMorphClass(), 'draft' => $report['role_copy_plan']['draft'],
            'copy_fingerprint' => $report['role_copy_plan']['fingerprint'],
            'publication' => ['uuid' => $publication['uuid'], 'version' => $publication['version'], 'fingerprint' => $this->publicationSnapshots->fingerprint($publication)],
            'roles' => $roles, 'users' => $users];
    }

    private function receipt(object $row, string $gymUuid): array
    {
        $receipt = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($receipt) || ($receipt['schema'] ?? null) !== 'gym_role_assignment_conversion_v1'
            || ! Str::isUuid((string) ($receipt['uuid'] ?? '')) || $row->uuid !== $receipt['uuid'] || $receipt['gym_uuid'] !== $gymUuid
            || (int) $row->gym_id !== $receipt['gym_id'] || (int) $row->version !== $receipt['version'] || $row->state !== $receipt['state']
            || ! in_array([$receipt['state'], $receipt['version']], [['converted', 1], ['rolled_back', 2]], true)
            || ! is_array($receipt['before'] ?? null) || ! is_array($receipt['after'] ?? null) || ! is_array($receipt['changes'] ?? null)
            || ! hash_equals($row->fingerprint, $this->hash($receipt))) {
            throw new RuntimeException('Invalid local employee conversion receipt; no assignments may be changed.');
        }

        return $receipt;
    }

    private function assertStorage(): void
    {
        if (! DB::getSchemaBuilder()->hasTable(self::TABLE)) {
            throw new RuntimeException('Prepare local employee conversion receipt storage before planning.');
        }
    }

    /** Offline, deliberately conservative row locks; production-sized locking needs restored-database rehearsal. */
    private function lock(): void
    {
        $tables = config('permission.table_names');
        foreach (['gyms', 'gym_role_drafts', 'gym_role_publications', $tables['roles'], $tables['permissions'], 'users', self::TABLE] as $table) {
            DB::table($table)->orderBy('id')->lockForUpdate()->get();
        }
        foreach ([$tables['role_has_permissions'], $tables['model_has_roles'], $tables['model_has_permissions']] as $table) {
            DB::table($table)->lockForUpdate()->get();
        }
    }

    private function hash(array $value): string
    {
        return hash('sha256', json_encode($this->canonical($value), JSON_THROW_ON_ERROR));
    }

    private function canonical(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as &$child) {
            if (is_array($child)) {
                $child = $this->canonical($child);
            }
        }

        return $value;
    }

    private function roleKey(): string
    {
        return config('permission.column_names.role_pivot_key') ?: 'role_id';
    }

    private function modelKey(): string
    {
        return config('permission.column_names.model_morph_key', 'model_id');
    }
}
