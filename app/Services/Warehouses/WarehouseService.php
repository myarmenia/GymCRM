<?php

namespace App\Services\Warehouses;

use App\Interfaces\Warehouses\WarehouseInterface;
use App\Models\Warehouse;
use App\Services\Access\InventoryAccessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WarehouseService
{
    protected $warehouseRepository;

    public function __construct(
        WarehouseInterface $warehouseRepository,
    )
    {
        $this->warehouseRepository = $warehouseRepository;
    }

    public function all(int $perPage = 100, string $pageName = 'page')
    {

        return Warehouse::query()->where(app(InventoryAccessService::class)->catalogConditions('warehouses'))
            ->with('gym')
            ->orderBy('id')
            ->paginate($perPage, pageName: $pageName);
    }

    public function find(int $id): Warehouse
    {
        if (config('permission.teams')) app(InventoryAccessService::class)->record('warehouses', $id);
        return $this->warehouseRepository->find($id);
    }

    public function forProductSelection(int $perPage = 100, string $pageName = 'page')
    {
        return Warehouse::query()->where('gym_id', app(InventoryAccessService::class)->selectionGymId())
            ->select(['id', 'name', 'gym_id', 'type', 'status'])->orderBy('id')->paginate($perPage, pageName: $pageName);
    }

    public function create(array $data): Warehouse
    {
        $user = auth()->user();
        $gymId = config('permission.teams') ? app(InventoryAccessService::class)->creationGym('warehouses') : $user?->gym_id;

        if ($gymId === null) {
            throw ValidationException::withMessages([
                'warehouse' => __('backend_messages.your_user_account_not_linked_gym'),
            ]);
        }

        $data['gym_id'] = (int) $gymId;

        return DB::transaction(function () use ($data): Warehouse {
            $warehouse = $this->warehouseRepository->create($data);


            return $warehouse;
        });
    }

    public function update(int $id, array $data): Warehouse
    {
        return DB::transaction(function () use ($id, $data): Warehouse {
            $warehouse = $this->find($id);
            if (config('permission.teams')) $data = \Illuminate\Support\Arr::only($data, ['name', 'type', 'phone', 'address', 'status']);

            $warehouse->update($data);


            return $warehouse;
        });
    }

    public function delete(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $warehouse = $this->find($id);

            $deleted = $warehouse->delete();

            return $deleted;
        });
    }
}
