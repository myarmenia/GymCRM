<?php

namespace App\Services\Memberships;

use App\DTO\Memberships\MembershipCategoryDTO;
use App\Interfaces\Memberships\MembershipCategoryInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class MembershipCategoryService
{
    public function __construct(protected MembershipCategoryInterface $membershipCategoryRepository)
    {
    }

    // ✅ արդեն գոյություն ունեցող մեթոդը
    public function getActiveCategories()
    {
        return $this->membershipCategoryRepository->active();
    }

    // ========== NEW METHODS ==========

    /**
     * Get all categories with pagination, respecting user roles
     */
    public function getAllPaginated(int $perPage = 15)
    {
        $user = Auth::user();
        return $this->membershipCategoryRepository->paginateForUser($user, $perPage);
    }

    /**
     * Get a single category by ID with translations
     */
    public function getById(int $id)
    {
        return $this->membershipCategoryRepository->getWithTranslations($id);
    }

    /**
     * Create a new category with translations
     */
    public function store(MembershipCategoryDTO $dto)
    {
        $user = Auth::user();

        $gymId = $user->hasRole('owner')
            ? $dto->gym_id
            : (config('permission.teams') ? $user->gym_id : ($dto->gym_id ?? $user->gym_id));

        if (!$gymId && !$user->hasRole('owner')) {
            throw new \Exception(__('backend_messages.gym_required'));
        }

        $data = [
            'gym_id' => $gymId,
            'active' => $dto->active,
            'slug'   => $dto->slug,
        ];

        return $this->membershipCategoryRepository->createWithTranslations($data, $dto->translations);
    }

    /**
     * Update an existing category and its translations
     */
    public function update(int $id, MembershipCategoryDTO $dto)
    {
        $category = $this->membershipCategoryRepository->getWithTranslations($id);
        $user = Auth::user();
        $gymId = $user->hasRole('owner') && $dto->gym_id_provided
            ? $dto->gym_id
            : $category->gym_id;

        if ($category->is_locked && (int) $category->gym_id !== (int) $gymId) {
            throw ValidationException::withMessages([
                'gym_id' => $category->lock_reason,
            ]);
        }

        $data = [
            'gym_id' => $gymId,
            'active' => $dto->active,
            'slug'   => $dto->slug,
        ];

        return $this->membershipCategoryRepository->updateWithTranslations($id, $data, $dto->translations);
    }

    /**
     * Delete a category (soft delete)
     */
    public function delete(int $id): bool
    {
        $category = $this->membershipCategoryRepository->getWithTranslations($id);

        if ($category->is_locked) {
            throw ValidationException::withMessages([
                'membership_category' => $category->lock_reason,
            ]);
        }

        return $this->membershipCategoryRepository->delete($id);
    }
}
