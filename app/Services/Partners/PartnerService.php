<?php

namespace App\Services\Partners;

use App\Interfaces\Partners\PartnerInterface;
use App\Models\Gym;
use App\Models\Partner;
use App\Services\Access\AccessService;
use Illuminate\Support\Facades\DB;

class PartnerService
{

    public function __construct(protected PartnerInterface $partnerRepository)
    {}

    /**
     * Բերում է միայն ընթացիկ օգտատիրոջ հյուրանոցի գործընկերներին
     */
    public function all(int $perPage = 10)
    {
        $this->authorize('partners.view');
        $gymId = auth()->user()->gym_id;
        abort_if(config('permission.teams') && $gymId === null, 403);

        // 💡 Ուղիղ Մոդելին դիմելու փոխարեն կանչում ենք Ռեպոզիտորիայի մեր նոր մեթոդը
        return $this->partnerRepository->getByGymWithPagination($gymId, $perPage);
    }

    public function find(int $id)
    {
        $partner = $this->partnerRepository->find($id);
        abort_if($partner === null, 404);
        $this->authorize('partners.update', $partner);

        return $partner;
    }

    public function create(array $data)
    {
        $this->authorize('partners.create');
        $data['gym_id'] = auth()->user()->gym_id;
        abort_if(config('permission.teams') && $data['gym_id'] === null, 403);

        return $this->partnerRepository->create($data);
    }

    public function update(int $id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            $partner = $this->find($id);
            if (config('permission.teams')) {
                unset($data['gym_id']);
            }

            return $this->partnerRepository->update($partner->id, $data);
        });
    }

    public function delete(int $id)
    {
        $partner = $this->partnerRepository->find($id);
        abort_if($partner === null, 404);
        $this->authorize('partners.delete', $partner);

        return $this->partnerRepository->delete($id);
    }

    public function capabilities(): ?array
    {
        if (! config('permission.teams')) {
            return null;
        }
        $actor = auth()->user();
        $gym = $actor?->gym_id === null ? null : Gym::query()->find($actor->gym_id);
        $decisions = app(AccessService::class)->decisions($actor,
            ['partners.view', 'partners.create', 'partners.update', 'partners.delete'], $gym);

        return ['view' => $decisions['partners.view'], 'create' => $decisions['partners.create'],
            'update' => $decisions['partners.update'], 'delete' => $decisions['partners.delete']];
    }

    public function authorize(string $permission, ?Partner $partner = null): void
    {
        if (! config('permission.teams')) {
            return;
        }
        $gymId = $partner?->gym_id ?? auth()->user()?->gym_id;
        $gym = $gymId === null ? null : Gym::query()->find($gymId);
        app(AccessService::class)->authorize(auth()->user(), $permission, $gym);
    }
}
