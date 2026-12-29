<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymModule;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\AccessService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StaffReadAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('sync.enabled', false);
        $this->seed(RoleSeeder::class);
        Role::query()->create(['name' => 'custom_support', 'guard_name' => 'web', 'g_name' => 'super_admin']);
    }

    public static function readRoles(): array
    {
        return [
            [['owner'], true, true], [['super_admin'], true, true], [['admin'], true, true],
            [['sales_manager'], false, true], [['manager'], false, true], [['founder'], false, true],
            [['accountant'], false, false], [['trainer'], false, false], [['cleaner'], false, false],
            [['custom_support'], false, false], [[], false, false],
            [['trainer', 'admin'], true, true], [['trainer', 'founder'], false, true],
        ];
    }

    #[DataProvider('readRoles')]
    public function test_staff_list_and_profile_have_separate_server_rules(array $roles, bool $listAllowed, bool $profileAllowed): void
    {
        $gym = Gym::query()->create(['name' => 'Local gym']);
        $actor = $this->staff($gym, $roles);
        $target = $this->staff($gym, ['trainer']);
        $before = $this->snapshot();
        $this->actingAs($actor);

        $list = $this->get(route('user.list', ['locale' => 'en']));
        $list->assertStatus($listAllowed ? 200 : 403);
        $profile = $this->get(route('user.show', ['locale' => 'en', 'id' => $target->id]));
        $profile->assertStatus($profileAllowed ? 200 : 403);
        if ($profileAllowed) {
            $profile->assertInertia(fn (Assert $page) => $page->component('Users/Show')
                ->where('user.id', $target->id)->where('canViewStaffList', $listAllowed)->etc());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function profileGymRoles(): array
    {
        return [['super_admin'], ['admin'], ['sales_manager'], ['manager'], ['founder']];
    }

    #[DataProvider('profileGymRoles')]
    public function test_profile_roles_cannot_read_foreign_staff_or_replace_scope_with_query_parameters(string $role): void
    {
        $gym = Gym::query()->create(['name' => 'Local gym']);
        $other = Gym::query()->create(['name' => 'Other gym']);
        $actor = $this->staff($gym, [$role]);
        $foreign = $this->staff($other, ['trainer']);
        $this->actingAs($actor)->get(route('user.show', [
            'locale' => 'en', 'id' => $foreign->id, 'gym_id' => $other->id,
        ]))->assertForbidden();
    }

    #[DataProvider('profileGymRoles')]
    public function test_unassigned_gym_roles_cannot_read_staff_lists_or_profiles(string $role): void
    {
        $actor = $this->staff(null, [$role]);
        $gym = Gym::query()->create(['name' => 'Local gym']);
        $target = $this->staff($gym, ['trainer']);
        $this->actingAs($actor);
        $this->get(route('user.list', ['locale' => 'en']))->assertForbidden();
        $this->get(route('user.show', ['locale' => 'en', 'id' => $target->id]))->assertForbidden();
    }

    public function test_platform_owner_without_gym_can_read_across_gyms_but_admin_filters_cannot_escape_their_gym(): void
    {
        $owner = $this->staff(null, ['owner']);
        $gym = Gym::query()->create(['name' => 'Local gym']);
        $other = Gym::query()->create(['name' => 'Other gym']);
        $admin = $this->staff($gym, ['admin']);
        $foreign = $this->staff($other, ['trainer']);
        $this->actingAs($owner)->get(route('user.show', ['locale' => 'en', 'id' => $foreign->id]))->assertOk();
        $this->get(route('user.list', ['locale' => 'en']))->assertInertia(fn (Assert $page) => $page
            ->where('users.data', fn ($rows) => collect($rows)->pluck('id')->contains($foreign->id))->etc());
        $this->actingAs($admin)->get(route('user.list', [
            'locale' => 'en', 'gym_id' => $other->id, 'role' => 'trainer',
        ]))->assertInertia(fn (Assert $page) => $page->where('users.data', [])->etc());
    }

    public function test_guests_cannot_read_staff_list_or_profile(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $target = $this->staff($gym, ['trainer']);
        $this->getJson(route('user.list', ['locale' => 'en']))->assertUnauthorized();
        $this->getJson(route('user.show', ['locale' => 'en', 'id' => $target->id]))->assertUnauthorized();
    }

    public function test_new_read_permissions_do_not_imply_each_other_attendance_or_profile_updates(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $actor = $this->staff($gym, ['custom_support']);
        GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => 'staff', 'enabled' => true]);
        foreach (['staff.view', 'staff.profile.view'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $access = app(AccessService::class);
        $actor->givePermissionTo('staff.view');
        $this->assertTrue($access->allows($actor, 'staff.view', $gym));
        $this->assertFalse($access->allows($actor, 'staff.profile.view', $gym));
        $actor->syncPermissions(['staff.profile.view']);
        $this->assertTrue($access->allows($actor, 'staff.profile.view', $gym));
        foreach (['staff.view', 'staff.attendance.record', 'staff.update', 'staff.roles.assign'] as $permission) {
            $this->assertFalse($access->allows($actor, $permission, $gym));
        }
        // The unused capability service cannot bypass the current server guards.
        $this->actingAs($actor)->get(route('user.list', ['locale' => 'en']))->assertForbidden();
    }

    public function test_sales_manager_update_redirects_to_an_accessible_page_without_granting_list_access(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $actor = $this->staff($gym, ['sales_manager']);
        $target = $this->staff($gym, ['trainer']);
        $this->actingAs($actor)->patch(route('user.update', ['locale' => 'en', 'id' => $target->id]), [
            'name' => 'Updated', 'surname' => $target->surname, 'email' => $target->email, 'roles' => ['trainer'], 'active' => true,
        ])->assertRedirect(route('dashboard', ['locale' => 'en']));
        $this->assertSame('Updated', $target->fresh()->name);
        $this->get(route('dashboard', ['locale' => 'en']))->assertOk();
        $this->get(route('user.list', ['locale' => 'en']))->assertForbidden();
    }

    public function test_self_role_change_uses_fresh_roles_for_the_redirect(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $actor = $this->staff($gym, ['admin']);
        $this->actingAs($actor)->patch(route('user.update', ['locale' => 'en', 'id' => $actor->id]), [
            'name' => $actor->name, 'surname' => $actor->surname, 'email' => $actor->email, 'roles' => ['trainer'], 'active' => true,
        ])->assertRedirect(route('dashboard', ['locale' => 'en']));
        $this->assertSame(['trainer'], $actor->fresh()->getRoleNames()->all());
    }

    private function staff(?Gym $gym, array $roles): User
    {
        $user = User::factory()->create(['gym_id' => $gym?->id, 'active' => true]);
        $user->assignRole($roles);

        return $user;
    }

    private function snapshot(): array
    {
        return collect(['users', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions',
            'role_has_permissions', 'gym_modules', 'attendance_sheets', 'activity_logs'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->get()->map(fn ($row) => (array) $row)->all()])->all();
    }
}
