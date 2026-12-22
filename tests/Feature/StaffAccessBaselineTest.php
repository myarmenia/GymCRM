<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaffAccessBaselineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('sync.enabled', false);
        $this->seed(RoleSeeder::class);
    }

    #[DataProvider('staffManagementRoles')]
    public function test_staff_forms_require_a_management_role(array $roles, bool $allowed): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff($gym, $roles);
        $target = $this->staff($gym);
        $this->actingAs($actor);

        $create = $this->get(route('user.create', ['locale' => 'en']));
        $edit = $this->get(route('user.edit', ['locale' => 'en', 'id' => $target->id]));

        if ($allowed) {
            $create->assertOk();
            $edit->assertOk();
        } else {
            $create->assertForbidden();
            $edit->assertForbidden();
        }
    }

    public static function staffManagementRoles(): array
    {
        return [
            'platform owner' => [['owner'], true],
            'gym super admin' => [['super_admin'], true],
            'gym admin' => [['admin'], true],
            'sales manager' => [['sales_manager'], true],
            'manager' => [['manager'], false],
            'founder' => [['founder'], false],
            'accountant' => [['accountant'], false],
            'cleaner' => [['cleaner'], false],
            'trainer' => [['trainer'], false],
            'no role' => [[], false],
            'manager with admin role' => [['manager', 'admin'], true],
        ];
    }

    #[DataProvider('rolesWithoutStaffManagement')]
    public function test_staff_writes_are_rejected_without_changing_records(array $roles): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff($gym, $roles);
        $target = $this->staff($gym, ['trainer']);
        $originalName = $target->name;
        $originalCount = User::query()->count();
        $this->actingAs($actor);

        $this->postJson(route('user.store', ['locale' => 'en']), [
            ...$this->payload('new-staff@example.test'),
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertForbidden();

        $this->patchJson(route('user.update', ['locale' => 'en', 'id' => $target->id]),
            $this->payload($target->email),
        )->assertForbidden();

        $this->assertSame($originalCount, User::query()->count());
        $this->assertSame($originalName, $target->fresh()->name);
        $this->assertSame(['trainer'], $target->fresh()->getRoleNames()->all());
    }

    public static function rolesWithoutStaffManagement(): array
    {
        return [
            'manager' => [['manager']],
            'founder' => [['founder']],
            'accountant' => [['accountant']],
            'cleaner' => [['cleaner']],
            'trainer' => [['trainer']],
            'no role' => [[]],
        ];
    }

    #[DataProvider('gymManagementRoles')]
    public function test_management_role_does_not_allow_access_to_another_gyms_employee(string $role): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $otherGym = Gym::query()->create(['name' => 'Other gym']);
        $actor = $this->staff($gym, [$role]);
        $target = $this->staff($otherGym, ['trainer']);
        $originalName = $target->name;
        $this->actingAs($actor);

        $this->get(route('user.edit', ['locale' => 'en', 'id' => $target->id]))->assertForbidden();
        $this->get(route('user.show', ['locale' => 'en', 'id' => $target->id]))->assertForbidden();
        $this->patchJson(route('user.update', ['locale' => 'en', 'id' => $target->id]),
            $this->payload($target->email),
        )->assertForbidden();

        $this->assertSame($originalName, $target->fresh()->name);
        $this->assertSame($otherGym->id, $target->fresh()->gym_id);
        $this->assertSame(['trainer'], $target->fresh()->getRoleNames()->all());
    }

    #[DataProvider('staffListRoles')]
    public function test_staff_list_excludes_employees_of_another_gym(string $role): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $otherGym = Gym::query()->create(['name' => 'Other gym']);
        $actor = $this->staff($gym, [$role]);
        $local = $this->staff($gym, ['trainer']);
        $this->staff($otherGym, ['trainer']);

        $this->actingAs($actor)
            ->get(route('user.list', ['locale' => 'en']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Users/List')
                ->where('users.data', fn ($users): bool => collect($users)->pluck('id')->sort()->values()->all()
                    === collect([$actor->id, $local->id])->sort()->values()->all())
                ->etc());
    }

    public static function gymManagementRoles(): array
    {
        return [
            'super admin' => ['super_admin'],
            'admin' => ['admin'],
            'sales manager' => ['sales_manager'],
        ];
    }

    public static function staffListRoles(): array
    {
        return [['super_admin'], ['admin']];
    }

    public function test_admin_without_a_gym_cannot_edit_an_employee(): void
    {
        $actor = $this->staff(null, ['admin']);
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $target = $this->staff($gym, ['trainer']);

        $this->actingAs($actor)
            ->get(route('user.edit', ['locale' => 'en', 'id' => $target->id]))
            ->assertForbidden();
    }

    public function test_platform_owner_can_edit_an_employee_without_sharing_their_gym(): void
    {
        $actor = $this->staff(null, ['owner']);
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $target = $this->staff($gym, ['trainer']);
        $this->actingAs($actor);

        $this->get(route('user.edit', ['locale' => 'en', 'id' => $target->id]))->assertOk();
        $this->patch(route('user.update', ['locale' => 'en', 'id' => $target->id]), [
            ...$this->payload($target->email),
            'gym_id' => $gym->id,
        ])->assertRedirect(route('user.list', ['locale' => 'en']));

        $this->assertSame('Updated staff', $target->fresh()->name);
        $this->assertSame($gym->id, $target->fresh()->gym_id);
        $this->assertSame(['manager'], $target->fresh()->getRoleNames()->all());
    }

    private function staff(?Gym $gym, array $roles = []): User
    {
        $user = User::factory()->create(['gym_id' => $gym?->id, 'active' => true]);
        $user->assignRole($roles);

        return $user;
    }

    private function payload(string $email): array
    {
        return [
            'name' => 'Updated staff',
            'surname' => 'Employee',
            'email' => $email,
            'roles' => ['manager'],
            'active' => true,
        ];
    }
}
