<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Gym;
use App\Models\MembershipCategory;
use App\Models\Person;
use App\Models\ScheduleName;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GenericTableAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('sync.enabled', false);
        $this->seed(RoleSeeder::class);
        Bus::fake();
    }

    #[DataProvider('nonManagementRoles')]
    public function test_non_management_roles_cannot_mutate_staff_in_their_own_or_another_gym(array $roles): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $otherGym = Gym::query()->create(['name' => 'Other gym']);
        $actor = $this->staff($gym, $roles);
        $target = $this->staff($gym);
        $foreign = $this->staff($otherGym);
        $this->actingAs($actor);

        foreach ([$target, $foreign] as $employee) {
            $original = $employee->fresh()->getAttributes();
            $this->patchJson('/tables/users/'.$employee->id.'/toggle-active')->assertForbidden();
            $this->deleteJson('/tables/users/'.$employee->id)->assertForbidden();
            $this->assertSame($original, $employee->fresh()->getAttributes());
        }

        $this->assertSame(0, ActivityLog::query()->count());
        Bus::assertNothingDispatched();
    }

    public static function nonManagementRoles(): array
    {
        return [
            'trainer' => [['trainer']],
            'manager' => [['manager']],
            'founder' => [['founder']],
            'accountant' => [['accountant']],
            'cleaner' => [['cleaner']],
            'no role' => [[]],
        ];
    }

    #[DataProvider('gymManagementRoles')]
    public function test_gym_management_cannot_toggle_or_delete_staff_from_another_gym(array $roles): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $otherGym = Gym::query()->create(['name' => 'Other gym']);
        $actor = $this->staff($gym, $roles);
        $target = $this->staff($otherGym);
        $original = $target->fresh()->getAttributes();
        $this->actingAs($actor);

        $this->patchJson('/tables/users/'.$target->id.'/toggle-active')->assertForbidden();
        $this->deleteJson('/tables/users/'.$target->id)->assertForbidden();

        $this->assertSame($original, $target->fresh()->getAttributes());
        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[DataProvider('gymManagementRoles')]
    public function test_gym_management_cannot_toggle_or_delete_a_platform_owner(array $roles): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff($gym, $roles);
        $target = $this->staff($gym, ['owner']);
        $original = $target->fresh()->getAttributes();
        $this->actingAs($actor);

        $this->patchJson('/tables/users/'.$target->id.'/toggle-active')->assertForbidden();
        $this->deleteJson('/tables/users/'.$target->id)->assertForbidden();

        $this->assertSame($original, $target->fresh()->getAttributes());
    }

    #[DataProvider('gymManagementRoles')]
    public function test_authorized_staff_status_changes_and_deletion_remain_available(array $roles): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff($gym, $roles);
        $target = $this->staff($gym);
        $this->actingAs($actor);

        $this->patchJson('/tables/users/'.$target->id.'/toggle-active')
            ->assertOk()->assertJsonPath('active', false);
        $this->assertFalse($target->fresh()->active);
        $this->deleteJson('/tables/users/'.$target->id)->assertOk();
        $this->assertSoftDeleted($target);
        $this->assertSame(0, ActivityLog::query()->count());
    }

    public static function gymManagementRoles(): array
    {
        return [
            'admin' => [['admin']],
            'super admin' => [['super_admin']],
            'sales manager' => [['sales_manager']],
            'manager with admin role' => [['manager', 'admin']],
        ];
    }

    public function test_admin_without_a_gym_cannot_mutate_staff_or_global_categories(): void
    {
        $actor = $this->staff(null, ['admin']);
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $target = $this->staff($gym);
        $category = MembershipCategory::query()->create(['slug' => 'global', 'gym_id' => null, 'active' => true]);
        $this->actingAs($actor);

        $this->patchJson('/tables/users/'.$target->id.'/toggle-active')->assertForbidden();
        $this->deleteJson('/tables/users/'.$target->id)->assertForbidden();
        $this->patchJson('/tables/membership-categories/'.$category->id.'/toggle-active')->assertForbidden();

        $this->assertTrue($target->fresh()->active);
        $this->assertTrue($category->fresh()->active);
    }

    #[DataProvider('unsafeColumns')]
    public function test_toggle_endpoint_rejects_sensitive_and_non_boolean_columns(string $column): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff($gym, ['admin']);
        $target = $this->staff($gym);
        $original = $target->fresh()->getAttributes();

        $this->actingAs($actor)->patchJson('/tables/users/'.$target->id.'/toggle-active', ['column' => $column])
            ->assertStatus(400);

        $this->assertSame($original, $target->fresh()->getAttributes());
        $this->assertSame(0, ActivityLog::query()->count());
    }

    public static function unsafeColumns(): array
    {
        return array_map(fn ($column) => [$column], [
            'gym_id', 'password', 'remember_token', 'version', 'name', 'email_verified_at', 'trainer_status',
        ]);
    }

    public function test_toggle_endpoint_rejects_a_structured_column_payload(): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff($gym, ['admin']);
        $target = $this->staff($gym);

        $this->actingAs($actor)->patchJson('/tables/users/'.$target->id.'/toggle-active', ['column' => ['gym_id']])
            ->assertUnprocessable();
        $this->assertTrue($target->fresh()->active);
    }

    public function test_model_allowlist_applies_even_to_platform_owners(): void
    {
        $actor = $this->staff(null, ['owner']);
        $this->actingAs($actor);

        foreach (['roles', 'permissions', 'owner-sales', 'financial-transactions', 'entry-permissions'] as $model) {
            $this->patchJson('/tables/'.$model.'/1/toggle-active')->assertNotFound();
            $this->deleteJson('/tables/'.$model.'/1')->assertNotFound();
        }
    }

    public function test_manager_can_mutate_own_warehouse_but_cannot_use_it_to_target_another_gym(): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $otherGym = Gym::query()->create(['name' => 'Other gym']);
        $actor = $this->staff($gym, ['manager']);
        $local = Warehouse::query()->create(['gym_id' => $gym->id, 'name' => 'Local', 'status' => true]);
        $foreign = Warehouse::query()->create(['gym_id' => $otherGym->id, 'name' => 'Foreign', 'status' => true]);
        $this->actingAs($actor);

        $this->patchJson('/tables/warehouses/'.$local->id.'/toggle-active', ['column' => 'status'])->assertOk();
        $this->assertFalse((bool) $local->fresh()->status);
        $this->patchJson('/tables/warehouses/'.$foreign->id.'/toggle-active', ['column' => 'status'])->assertForbidden();
        $this->deleteJson('/tables/warehouses/'.$foreign->id)->assertForbidden();
        $this->deleteJson('/tables/warehouses/'.$local->id)->assertOk();

        $this->assertSoftDeleted($local);
        $this->assertTrue((bool) $foreign->fresh()->status);
        $this->assertNotSoftDeleted($foreign);
    }

    public function test_localized_warehouse_routes_check_the_same_permissions_and_resource_type(): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff($gym, ['admin']);
        $target = $this->staff($gym);
        $warehouse = Warehouse::query()->create(['id' => $target->id, 'gym_id' => $gym->id, 'name' => 'Local', 'status' => true]);
        $this->actingAs($actor);

        // Give both resource kinds the same numeric ID, as happens naturally in production.
        $this->patchJson('/en/warehouse/users/'.$warehouse->id.'/toggle-active')->assertNotFound();
        $this->deleteJson('/en/warehouse/users/'.$warehouse->id)->assertNotFound();
        $this->assertTrue($target->fresh()->active);

        $this->patchJson('/en/warehouse/warehouses/'.$warehouse->id.'/toggle-active', ['column' => 'status'])->assertOk();
        $actor->syncRoles(['trainer']);
        $this->patchJson('/en/warehouse/warehouses/'.$warehouse->id.'/toggle-active', ['column' => 'status'])->assertForbidden();
        $this->deleteJson('/en/warehouse/warehouses/'.$warehouse->id)->assertForbidden();
        $this->assertFalse((bool) $warehouse->fresh()->status);
        $this->assertNotSoftDeleted($warehouse);
    }

    public function test_shared_people_and_schedules_cannot_be_globally_changed_by_one_gym(): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $otherGym = Gym::query()->create(['name' => 'Other gym']);
        $actor = $this->staff($gym, ['admin']);
        $person = Person::query()->create([
            'name' => 'Shared visitor', 'email' => 'shared@example.test', 'password' => 'password', 'phone' => '37499123456',
        ]);
        $person->gyms()->attach([$gym->id, $otherGym->id]);
        $schedule = ScheduleName::query()->create(['name' => 'Shared schedule', 'status' => true]);
        $schedule->gymSchedules()->createMany([['gym_id' => $gym->id], ['gym_id' => $otherGym->id]]);
        $this->actingAs($actor);

        $this->deleteJson('/tables/people/'.$person->id)->assertOk();
        $this->deleteJson('/tables/schedule-names/'.$schedule->id)->assertForbidden();
        $this->patchJson('/tables/schedule-names/'.$schedule->id.'/toggle-active', ['column' => 'status'])->assertForbidden();

        $this->assertNotSoftDeleted($person);
        $this->assertSoftDeleted('gym_person', ['person_id' => $person->id, 'gym_id' => $gym->id]);
        $this->assertSame([$otherGym->id], $person->fresh()->gyms->modelKeys());
        $this->assertNotSoftDeleted($schedule);
        $this->assertTrue($schedule->fresh()->status);
    }

    public function test_platform_owner_can_manage_staff_across_gyms(): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff(null, ['owner']);
        $target = $this->staff($gym);
        $this->actingAs($actor);

        $this->patchJson('/tables/users/'.$target->id.'/toggle-active')->assertOk();
        $this->deleteJson('/tables/users/'.$target->id)->assertOk();
        $this->assertSoftDeleted($target);
    }

    private function staff(?Gym $gym, array $roles = []): User
    {
        $user = User::factory()->create(['gym_id' => $gym?->id, 'active' => true]);
        $user->assignRole($roles);

        return $user;
    }
}
