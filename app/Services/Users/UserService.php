<?php

namespace App\Services\Users;

use App\Interfaces\Users\UserInterface;
use App\Models\EntryPermission;
use App\Models\User;
use App\Services\EntryCodes\EntryCodeService;
use App\Services\FileUploadService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class UserService
{
    public function __construct(
        protected UserInterface $userRepository,
        protected EntryCodeService $entryCodeService,
        protected FileUploadService $fileUploadService,
        protected StaffAccessService $staffAccessService
    ) {}

    public function getAllPaginated(array $filters = [], int $perPage = 10)
    {
        return $this->userRepository
            ->paginateForUser(auth()->user(), $perPage, $filters);
    }

    public function getById($id)
    {
        // return $this->userRepository->getById($id)->load('roles');
        return $this->userRepository->findOrFail($id, config('permission.teams') ? [] : ['roles']);
    }

    public function store($data)
    {
        return DB::transaction(function () use ($data) {
            return $this->staffAccessService->withRoles(Auth::user(), $data, null, function ($roles) use ($data) {
                $dataStore = $this->dataToArray($data);
                $user = $this->userRepository->create($dataStore);

                if ($data->image instanceof UploadedFile) {
                    $user->update([
                        'image' => $this->storeProfileImage($data->image, $user->uuid, 'users'),
                    ]);
                }
                $this->staffAccessService->assignRoles($user, $roles);

                Log::info('User created with ID: '.$user->id);

                // Փոխված տողը ստորև
                if (! empty($data->entry_code_id)) {
                    EntryPermission::create([
                        'entry_code_id' => $data->entry_code_id,
                        'relation_type' => User::class,
                        'relation_id' => $user->id,
                        'status' => 1,
                    ]);

                    $this->entryCodeService->activateEntryCode($data->entry_code_id, true);
                }

                return $user;
            });
        });
    }

    public function update($id, $data)
    {
        return DB::transaction(function () use ($id, $data) {
            $existingUser = $this->userRepository->findOrFail($id);

            return $this->staffAccessService->withRoles(Auth::user(), $data, $existingUser, function ($roles) use ($id, $data, $existingUser) {
                $dataUpdate = $this->dataToArray($data, $existingUser);

                if (empty($dataUpdate['password'])) {
                    unset($dataUpdate['password']);
                }

                $user = $this->userRepository->update($id, $dataUpdate);
                $this->staffAccessService->assignRoles($user, $roles, true);

                $oldEntryCodeId = $user->entryPermissions()->first()?->entry_code_id;

                if ($oldEntryCodeId) {
                    $this->entryCodeService->activateEntryCode($oldEntryCodeId, false);
                }

                // Remove all existing entry_permissions for this user
                $user->entryPermissions()->delete();

                // Create new association if entry_code_id is provided
                if (! empty($data->entry_code_id)) {   // <--- ուղղված
                    EntryPermission::create([
                        'entry_code_id' => $data->entry_code_id,
                        'relation_type' => User::class,
                        'relation_id' => $user->id,
                        'status' => 1,
                    ]);

                    $this->entryCodeService->activateEntryCode($data->entry_code_id, true);
                }

                return $user;
            });
        });
    }

    protected function dataToArray($data, ?User $existingUser = null)
    {

        $authUser = Auth::user();

        if (! config('permission.teams')) {
            if ($authUser->hasRole('owner')) {
                if (empty($data->gym_id)) {
                    throw new \Exception('Gym is required');
                }
            } else {
                $data->gym_id = $authUser->gym_id;
            }
        }

        $array = $data->toArray();

        if (($array['image'] ?? null) instanceof UploadedFile) {
            if ($existingUser?->image && Storage::disk('public')->exists($existingUser->image)) {
                Storage::disk('public')->delete($existingUser->image);
            }

            if ($existingUser !== null) {
                $array['image'] = $this->storeProfileImage($array['image'], $existingUser->uuid, 'users');
            } else {
                unset($array['image']);
            }
        } elseif ($existingUser) {
            $array['image'] = $array['image'] ?? $existingUser->image;
        }

        return $array;

    }

    private function storeProfileImage(UploadedFile $image, string $uuid, string $ownerType): string
    {
        return $image->store("{$ownerType}/{$uuid}", 'public');
    }

    public function getTrainers()
    {
        return $this->userRepository->getTrainersWithSchedulesByGymId();
    }
}
