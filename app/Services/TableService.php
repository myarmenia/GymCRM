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
use App\Services\Access\AccessService;
use App\Services\Users\ScopedStaffRoleService;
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

        $query = $modelClass::query();
        if (config('permission.teams') && in_array($modelClass, [EntryCode::class, Warehouse::class, InventoryCategory::class, InventoryProduct::class], true)
            && DB::transactionLevel() > 0) $query->lockForUpdate();

        return $query->findOrFail($id);
    }

    public function toggleChange(string $model, $id, string $column = 'active'): bool
    {
        return DB::transaction(function () use ($model, $id, $column): bool {
            $item = $this->find($model, $id);
            if (config('permission.teams') && $item instanceof User) {
                abort_unless($column === 'active', 400, 'This column cannot be toggled.');

                return app(ScopedStaffRoleService::class)->mutate(auth()->user(), $item, 'staff.status.update', function (User $current): bool {
                    $current->active = ! $current->active;
                    $current->save();

                    return (bool) $current->active;
                });
            }
            $this->ensureCanUseGenericMutation($item, 'update');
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
            if (config('permission.teams') && $item instanceof User) {
                app(ScopedStaffRoleService::class)->mutate(auth()->user(), $item, 'staff.delete', fn (User $current) => $current->delete());

                return;
            }
            if (config('permission.teams') && $item instanceof Person) {
                $item = Person::query()->lockForUpdate()->findOrFail($item->id);
            }
            $this->ensureCanUseGenericMutation($item, 'delete');
            if (config('permission.teams') && $item instanceof InventoryCategory) {
                app(\App\Services\Category\CategoryService::class)->delete((int) $item->id);
                return;
            }
            $item->delete();
        });
    }

    private function ensureCanUseGenericMutation(Model $item, ?string $mutation = null): void
    {
        $user = auth()->user();
        if (config('permission.teams') && ($item instanceof Warehouse || $item instanceof InventoryCategory || $item instanceof InventoryProduct)) {
            app(\App\Services\Access\InventoryAccessService::class)->authorize(
                $item instanceof Warehouse ? 'warehouses' : ($item instanceof InventoryCategory ? 'categories' : 'products'), (int) $item->gym_id,
            );
            return;
        }
        if (config('permission.teams') && $item instanceof EntryCode) {
            app(\App\Services\Access\EntryControlAccessService::class)->authorizeCodes((int) $item->gym_id, $mutation ?? 'update');
            return;
        }
        if (config('permission.teams') && $item instanceof Partner) {
            abort_unless(in_array($mutation, ['update', 'delete'], true), 403);
            app(AccessService::class)->authorize($user, 'partners.'.$mutation, Gym::query()->find($item->gym_id));

            return;
        }
        if (config('permission.teams') && $item instanceof Person) {
            abort_unless($mutation === 'delete', 400, 'Client status changes use the block action.');
            app(\App\Services\People\MemberAccessService::class)->authorize($user, 'members.delete', $item);
            return;
        }
        if (config('permission.teams') && ($item instanceof MembershipPlan || $item instanceof MembershipCategory)) {
            app(\App\Services\MembershipSales\MembershipAccessService::class)->authorize(
                $item instanceof MembershipPlan ? 'plans' : 'categories', gymId: (int) $item->gym_id,
            );
            if ($item instanceof MembershipPlan && $item->is_locked) {
                abort(422, $item->lock_reason ?? 'This membership plan cannot be changed.');
            }
            return;
        }
        if (config('permission.teams') && $item instanceof Discount) {
            app(\App\Services\Access\SectionAccessService::class)->authorize('discounts', (int) $item->gym_id);
            return;
        }
        if (config('permission.teams') && $item instanceof ScheduleName) {
            app(\App\Services\Access\SectionAccessService::class)->schedule((int) $item->id, true);
            return;
        }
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
