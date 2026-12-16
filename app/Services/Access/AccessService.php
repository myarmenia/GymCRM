<?php

namespace App\Services\Access;

use App\Models\Gym;
use App\Models\User;
use App\Services\Gyms\GymModuleService;
use App\Support\Access\AccessCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Explicit capability checks for reviewed modules.
 * Record ownership, delegation and business rules must still be checked separately.
 */
class AccessService
{
    public function __construct(
        private readonly AccessCatalog $catalog,
        private readonly GymModuleService $modules,
        private readonly GymPermissionContext $context,
    ) {}

    /**
     * Gym permissions require an explicit local gym. Platform permissions require
     * no gym context and are reserved for the platform owner. A known owner may
     * access any existing gym even when its modules are disabled/unconfigured.
     * No roles, permissions or module defaults are created by a check.
     */
    public function allows(?User $actor, string $permission, ?Gym $gym = null): bool
    {
        return $this->decisions($actor, [$permission], $gym)[$permission];
    }

    /** Resolve a screen's actions in one fresh identity/context boundary. */
    public function decisions(?User $actor, array $permissions, ?Gym $gym = null): array
    {
        $denied = array_fill_keys($permissions, false);
        if (! $this->isLocalRecord($actor)) {
            return $denied;
        }

        try {
            // The boundary re-reads identity/assignment, checks scoped integrity,
            // and clears reused permission relations before restoring context.
            return $this->context->forUser($actor, function (User $user, bool $owner) use ($permissions, $gym, $denied): array {
                $result = $denied;
                $localGym = $this->isLocalRecord($gym) && Gym::query()->whereKey($gym->getKey())->exists();
                $modules = [];
                foreach ($permissions as $permission) {
                    $moduleKey = $this->catalog->moduleForPermission($permission);
                    if ($moduleKey === null) {
                        continue;
                    }
                    if ($this->catalog->module($moduleKey)['assignment_scope'] === 'platform') {
                        $result[$permission] = $gym === null && $owner;
                    } elseif ($localGym && $owner) {
                        $result[$permission] = true;
                    } elseif ($localGym && (int) $user->gym_id === (int) $gym->getKey()) {
                        $modules[$moduleKey] ??= $this->modules->enabledForGym((int) $gym->getKey(), $moduleKey);
                        $result[$permission] = $modules[$moduleKey] && $user->checkPermissionTo($permission, 'web');
                        // Manual attendance needs both the entry-control grant and the target's existing permission.
                        if (in_array($permission, ['members.visits.record', 'staff.attendance.record'], true)) {
                            $modules['entry_control'] ??= $this->modules->enabledForGym((int) $gym->getKey(), 'entry_control');
                            $result[$permission] = $result[$permission] && $modules['entry_control']
                                && $user->checkPermissionTo('entry.scan.manual', 'web');
                        }
                    }
                }

                return $result;
            });
        } catch (HttpException $error) {
            if ($error->getStatusCode() !== 403) {
                throw $error;
            }

            return $denied;
        } catch (ModelNotFoundException) {
            // A gym deleted between the scope check and the module read is denied.
            return $denied;
        }
    }

    public function authorize(?User $actor, string $permission, ?Gym $gym = null): void
    {
        abort_unless($this->allows($actor, $permission, $gym), 403);
    }

    private function isLocalRecord(?Model $model): bool
    {
        return $model !== null && $model->exists && $model->getKey() !== null
            && $model->getConnection()->getName() === DB::getDefaultConnection();
    }
}
