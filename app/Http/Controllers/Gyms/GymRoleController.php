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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use Inertia\Inertia;
use Inertia\Response;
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

    public function index(string $locale): Response|RedirectResponse
    {
        $actor = $this->access->actor(auth()->user());
        if (! $actor->hasRole('owner', 'web')) {
            abort_if($actor->gym_id === null, 403);
            $gym = Gym::query()->findOrFail($actor->gym_id);

            return redirect()->route('gym.roles.edit', ['locale' => $locale, 'gym' => $gym->id]);
        }

        return Inertia::render('Gyms/Roles', $this->data($actor));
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
        }

        return response()->json(['editor' => $this->data($actor, $gym), 'message' => __('gym_roles.saved')]);
    }

    private function ready(): bool
    {
        return Schema::hasTable('gym_role_drafts') && Schema::hasColumn('gym_role_drafts', 'revision_history');
    }

    private function data(User $actor, ?Gym $gym = null): array
    {
        $owner = $actor->hasRole('owner', 'web');
        $ready = $this->ready();
        $draft = $gym !== null && $ready ? $this->drafts->find($actor, $gym->id) : null;
        $text = __('gym_roles');
        $configuration = null;
        $problem = null;
        if ($gym !== null && $ready) {
            try {
                $configuration = $draft === null ? $this->template->snapshot()
                    : $this->snapshots->decode((object) $draft->getAttributes());
            } catch (InvalidArgumentException|LogicException) {
                $problem = $text['invalid_draft'];
            }
        }
        $roles = [];
        foreach ($configuration['roles'] ?? [] as $key => $definition) {
            $roles[] = ['key' => $key, 'label' => $text['roles'][$key] ?? $key, 'permissions' => $definition['permissions']];
        }
        $permissions = [];
        foreach ($configuration['permission_scope'] ?? [] as $permission) {
            $module = $this->catalog->moduleForPermission($permission);
            $permissions[] = ['key' => $permission, 'label' => $text['permissions'][$permission] ?? $permission,
                'module' => $module, 'moduleLabel' => __('gym_modules.modules.'.$module)];
        }

        return [
            'gym' => $gym?->only('id', 'name'),
            'gyms' => $owner ? Gym::query()->orderBy('name')->get(['id', 'name'])->toArray() : [],
            'isOwner' => $owner, 'storageReady' => $ready, 'configured' => $draft !== null,
            'canInitialize' => $gym !== null && $ready && $problem === null && $draft === null && Route::has('gym.roles.initialize'),
            'draft' => $draft === null ? null : ['uuid' => $draft->uuid, 'version' => $draft->version],
            'roles' => $roles, 'permissions' => $permissions, 'readProblem' => $problem,
            'deliveryMode' => Route::has('gym.roles.initialize') ? (config('sync.enabled') ? 'queued' : 'disabled') : 'import',
            'restrictionsActive' => false, 'text' => $text,
        ];
    }
}
