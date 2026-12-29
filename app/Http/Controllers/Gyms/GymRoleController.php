<?php

namespace App\Http\Controllers\Gyms;

use App\Http\Controllers\Controller;
use App\Http\Requests\Gyms\UpdateGymRolesRequest;
use App\Models\Gym;
use App\Models\User;
use App\Services\Access\GymRoleDraftService;
use App\Services\Access\GymRoleEditorAccess;
use App\Support\Access\AccessCatalog;
use App\Support\Access\GymRoleDraftSnapshot;
use App\Support\Access\GymRoleTemplate;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class GymRoleController extends Controller
{
    public function __construct(
        private readonly GymRoleDraftService $drafts,
        private readonly GymRoleEditorAccess $access,
        private readonly GymRoleDraftSnapshot $snapshots,
        private readonly GymRoleTemplate $template,
        private readonly AccessCatalog $catalog,
    ) {}

    public function index(string $locale): RedirectResponse
    {
        $actor = $this->access->actor(auth()->user());
        abort_if($actor->gym_id === null, 403);
        $gym = Gym::query()->findOrFail($actor->gym_id);

        return redirect()->route('gym.roles.edit', ['locale' => $locale, 'gym' => $gym->id]);
    }

    public function edit(string $locale, Gym $gym): Response
    {
        $actor = $this->access->forGym(auth()->user(), $gym->id);

        return Inertia::render('Gyms/Roles', $this->data($actor, $gym));
    }

    public function initialize(string $locale, Gym $gym): JsonResponse
    {
        $actor = $this->access->forGym(auth()->user(), $gym->id);
        abort_unless(Route::has('gym.roles.initialize'), 404);
        abort_unless($this->ready(), 503, __('gym_roles.storage_missing'));
        $this->drafts->initialize($actor, $gym->id);

        return response()->json(['editor' => $this->data($actor, $gym), 'message' => __('gym_roles.initialized')]);
    }

    public function update(UpdateGymRolesRequest $request, string $locale, Gym $gym): JsonResponse
    {
        $actor = $this->access->forGym($request->user(), $gym->id);
        abort_unless($this->ready(), 503, __('gym_roles.storage_missing'));
        try {
            $this->drafts->updatePermissions($actor, $gym->id, (int) $request->validated('version'),
                $request->validated('roles'), $request->validated('draft_uuid'));
        } catch (HttpException $error) {
            if ($error->getStatusCode() !== 409) {
                throw $error;
            }

            return response()->json(['message' => __('gym_roles.stale'), 'code' => 'stale_draft'], 409);
        } catch (InvalidArgumentException) {
            return response()->json(['message' => __('gym_roles.invalid_draft')], 409);
        } catch (RuntimeException $error) {
            if ($error instanceof QueryException) {
                throw $error;
            }

            return response()->json(['message' => __('gym_roles.invalid_draft'), 'code' => 'publication_requires_review'], 409);
        }

        return response()->json(['editor' => $this->data($actor, $gym), 'message' => __(config('permission.teams') ? 'gym_roles.saved_live' : 'gym_roles.saved')]);
    }

    private function ready(): bool
    {
        return Schema::hasTable('gym_role_drafts') && Schema::hasColumn('gym_role_drafts', 'revision_history');
    }

    private function data(User $actor, ?Gym $gym = null): array
    {
        $ready = $this->ready();
        $draft = $gym !== null && $ready ? $this->drafts->find($actor, $gym->id) : null;
        $text = __('gym_roles');
        if (config('permission.teams')) {
            $text['save'] = $text['save_live'];
        }
        $configuration = null;
        $problem = null;
        if ($gym !== null && $ready) {
            try {
                $configuration = $draft === null ? $this->template->snapshot()
                    : $this->snapshots->decode((object) $draft->getAttributes());
                $configuration = $this->drafts->editorConfiguration($configuration, $draft === null ? null : $gym->id);
            } catch (InvalidArgumentException|LogicException|RuntimeException) {
                $problem = $text['invalid_draft'];
            }
        }
        $roles = [];
        foreach ($configuration['roles'] ?? [] as $key => $definition) {
            $roles[] = ['key' => $key, 'label' => $text['roles'][$key] ?? $key, 'permissions' => $definition['permissions']];
        }
        $permissions = [];
        // Display catalog order; persisted permission scopes retain their canonical order.
        $orderedPermissions = array_intersect($this->catalog->permissions(), $configuration['permission_scope'] ?? []);
        foreach ($orderedPermissions as $permission) {
            $module = $this->catalog->moduleForPermission($permission);
            if ($permission === 'members.notes.create' || ! in_array($permission, $this->catalog->editorPermissions($module), true)) {
                continue;
            }
            $permissions[] = ['key' => $permission, 'label' => $text['permissions'][$permission] ?? $permission,
                'module' => $module, 'moduleLabel' => __('gym_modules.modules.'.$module)];
        }
        $availability = $gym !== null && $ready ? $this->drafts->moduleAvailability($gym->id) : [];
        foreach ($availability as &$module) {
            $module['message'] = $module['enabled'] ? null : __('gym_roles.module_unavailable_notice', [
                'modules' => implode(', ', array_map(fn ($key) => __('gym_modules.modules.'.$key), $module['blockedBy'])),
            ]);
        }
        unset($module);

        return [
            'gym' => $gym?->only('id', 'name'),
            'gyms' => [],
            'isOwner' => false, 'storageReady' => $ready, 'configured' => $draft !== null,
            'canInitialize' => $gym !== null && $ready && $problem === null && $draft === null && Route::has('gym.roles.initialize'),
            'draft' => $draft === null ? null : ['uuid' => $draft->uuid, 'version' => $draft->version],
            'roles' => $roles, 'permissions' => $permissions, 'readProblem' => $problem,
            'moduleAvailability' => $availability,
            'deliveryMode' => Route::has('gym.roles.initialize') ? (config('sync.enabled') ? 'queued' : 'disabled') : 'import',
            'restrictionsActive' => (bool) config('permission.teams'), 'text' => $text,
        ];
    }
}
