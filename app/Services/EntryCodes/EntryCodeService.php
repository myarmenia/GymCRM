<?php

namespace App\Services\EntryCodes;

use App\Interfaces\EntryCodes\EntryCodeInterface;
use App\Models\EntryCode;
use App\Models\Gym;
use Illuminate\Support\Facades\DB;

class EntryCodeService
{
    public function __construct(protected EntryCodeInterface $entryCodeRepository) {}

    public function getAllPaginated(int $perPage = 10, array $filters = [])
    {
        app(\App\Services\Access\EntryControlAccessService::class)->authorizeCodes();
        return $this->entryCodeRepository->paginate($perPage, $filters);
    }

    

    public function find(int $id)
    {
        if (config('permission.teams')) app(\App\Services\Access\EntryControlAccessService::class)->code($id, 'update');
        return $this->entryCodeRepository->find($id);
    }

    public function create(array $data)
    {
        app(\App\Services\Access\EntryControlAccessService::class)->authorizeCodes((int) $data['gym_id'], 'create');

        return $this->persist($data);
    }

    private function persist(array $data)
    {
        $gym = Gym::query()->findOrFail((int) $data['gym_id']);
        $data['type'] = $gym->resolvedEntryCodeType();

        return $this->entryCodeRepository->create($data);
    }

    public function createForGym(int $gymId, string $token): EntryCode
    {
        if (config('permission.teams')) {
            app(\App\Services\Access\AccessService::class)->authorize(auth()->user(), 'members.create', Gym::query()->find($gymId));
        }
        return $this->persist([
            'gym_id' => $gymId,
            'token' => $token,
            'activation' => false,
        ]);
    }

    public function update(int $id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            /** @var EntryCode $entryCode */
            $entryCode = config('permission.teams')
                ? EntryCode::query()->with('gym')->lockForUpdate()->findOrFail($id)
                : $this->entryCodeRepository->find($id);
            app(\App\Services\Access\EntryControlAccessService::class)->authorizeCodes((int) $entryCode->gym_id, 'update');
            if (isset($data['gym_id'])) app(\App\Services\Access\EntryControlAccessService::class)->authorizeCodes((int) $data['gym_id'], 'update');
            $entryCode = $this->entryCodeRepository->update($id, $data);

            return $entryCode;
        });
    }

    public function delete(int $id)
    {
        return DB::transaction(function () use ($id) {
            /** @var EntryCode $entryCode */
            $entryCode = config('permission.teams')
                ? EntryCode::query()->with('gym')->lockForUpdate()->findOrFail($id)
                : $this->entryCodeRepository->find($id);
            app(\App\Services\Access\EntryControlAccessService::class)->authorizeCodes((int) $entryCode->gym_id, 'delete');
            $deleted = $this->entryCodeRepository->delete($id);


            return $deleted;
        });
    }

    /**
     * Get gyms for dropdown based on user role
     */
    public function getGymsForCurrentUser(string $action = 'view')
    {
        app(\App\Services\Access\EntryControlAccessService::class)->authorizeCodes(action: $action);
        $user = auth()->user();

        $owner = config('permission.teams')
            ? app(\App\Services\Access\GymPermissionContext::class)->isPlatformOwner($user) : $user->hasRole('owner');
        if ($owner) {
            return Gym::all();
        }

        // For non-owner, return only the gym(s) they belong to
        $gymId = $user->gym_id ?? null;
        if ($gymId) {
            return Gym::where('id', $gymId)->get();
        }

        return collect();
    }

    public function getByGymId(int $gymId, ?int $currentId = null)
    {
        return $this->entryCodeRepository->getByGymId($gymId, $currentId);
    }

    public function activateEntryCode(int $entryCodeId, bool $active = true): void
    {
        $this->entryCodeRepository->activate($entryCodeId, $active);
    }
}
