<?php

namespace App\Services;

use App\Models\Discount;
use App\Models\EntryCode;
use App\Models\Gym;
use App\Models\InventoryCategory;
use App\Models\InventoryProduct;
use App\Models\MembershipCategory;
use App\Models\MembershipPlan;
use App\Models\Partner;
use App\Models\Person;
use App\Models\ScheduleName;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Users\StaffAccessService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TableService
{
    public function __construct(protected StaffAccessService $staffAccessService) {}

    protected function getModelClass(string $model): string
    {
        return match (Str::lower(Str::studly(Str::singular($model)))) {
            'user' => User::class,
            'person' => Person::class,
            'gym' => Gym::class,
            'entrycode' => EntryCode::class,
            'partner' => Partner::class,
            'warehouse' => Warehouse::class,
            'inventoryproduct' => InventoryProduct::class,
            'inventorycategory' => InventoryCategory::class,
            'membershipcategory' => MembershipCategory::class,
            'membershipplan' => MembershipPlan::class,
            'discount' => Discount::class,
            'schedulename' => ScheduleName::class,
            default => abort(404, 'Model not found'),
        };
    }

    public function find(string $model, $id): Model
    {
        $modelClass = $this->getModelClass($model);

        return $modelClass::findOrFail($id);
    }

    public function toggleChange(string $model, $id, string $column = 'active'): bool
    {
        return DB::transaction(function () use ($model, $id, $column): bool {
            $item = $this->find($model, $id);
            $this->ensureCanUseGenericMutation($item);
            $columns = match ($item::class) {
                User::class, MembershipCategory::class, MembershipPlan::class => ['active'],
                EntryCode::class, Partner::class, Warehouse::class, InventoryProduct::class,
                InventoryCategory::class, Discount::class, ScheduleName::class => ['status'],
                default => [],
            };
            abort_unless(in_array($column, $columns, true), 400, 'This column cannot be toggled.');
            abort_unless(array_key_exists($column, $item->getAttributes()) || isset($item->$column), 400);
            $item->$column = ! $item->$column;
            $item->save();

            return (bool) $item->$column;
        });
    }

    public function delete(string $model, $id): void
    {
        DB::transaction(function () use ($model, $id): void {
            $item = $this->find($model, $id);
            $this->ensureCanUseGenericMutation($item);
            $item->delete();
        });
    }

    private function ensureCanUseGenericMutation(Model $item): void
    {
        $user = auth()->user();
        $roles = match ($item::class) {
            Gym::class => ['owner'],
            Warehouse::class, InventoryProduct::class => ['owner', 'admin', 'super_admin', 'sales_manager', 'manager'],
            default => ['owner', 'admin', 'super_admin', 'sales_manager'],
        };
        abort_unless($user?->hasAnyRole($roles), 403);

        if ($item instanceof User) {
            $this->staffAccessService->authorizeManagement($user, $item);
        } elseif (! $user->hasRole('owner')) {
            abort_unless($user->gym_id !== null, 403);
            $gymId = (int) $user->gym_id;

            // Shared records must not be globally changed on behalf of just one gym.
            $belongsToGym = match (true) {
                $item instanceof Person => $item->gyms()->where('gyms.id', $gymId)->exists()
                    && ! $item->gyms()->where('gyms.id', '!=', $gymId)->exists(),
                $item instanceof ScheduleName => $item->gymSchedules()->where('gym_id', $gymId)->exists()
                    && ! $item->gymSchedules()->where('gym_id', '!=', $gymId)->exists(),
                default => $item->getAttribute('gym_id') !== null && (int) $item->getAttribute('gym_id') === $gymId,
            };
            abort_unless($belongsToGym, 403, 'This resource does not belong exclusively to your gym.');
        }

        if ($item instanceof MembershipPlan && $item->is_locked) {
            abort(422, $item->lock_reason ?? 'This membership plan cannot be changed.');
        }
    }

}
