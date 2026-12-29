<?php

namespace Tests\Feature;

use App\DTO\User\UserDTO;
use App\Models\ActivityLog;
use App\Models\Gym;
use App\Models\User;
use App\Services\Users\UserService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StaffRoleAssignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('sync.enabled', false);
        $this->seed(RoleSeeder::class);
        Bus::fake();
    }

    #[DataProvider('gymManagers')]
    public function test_gym_managers_cannot_grant_owner_when_creating_updating_or_editing_themselves(array $roles): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff($gym, $roles);
        $target = $this->staff($gym, ['trainer']);
        $this->actingAs($actor);
        $count = User::query()->count();
        $originalName = $target->name;

        $this->postJson(route('user.store', ['locale' => 'en']), [
            ...$this->payload('new-staff@example.test', ['owner']),
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertForbidden();
        $this->patchJson(route('user.update', ['locale' => 'en', 'id' => $target->id]),
            $this->payload($target->email, ['trainer', 'owner']),
        )->assertForbidden();
        $this->patchJson(route('user.update', ['locale' => 'en', 'id' => $actor->id]),
            $this->payload($actor->email, [...$roles, 'owner']),
        )->assertForbidden();

        $this->assertSame($count, User::query()->count());
        $this->assertSame($originalName, $target->fresh()->name);
        $this->assertSame(['trainer'], $target->fresh()->getRoleNames()->all());
        $this->assertFalse($actor->fresh()->hasRole('owner'));
        $this->assertSame(0, ActivityLog::query()->count());
        Bus::assertNothingDispatched();
    }

    #[DataProvider('gymManagers')]
    public function test_gym_managers_cannot_edit_a_platform_owner_even_without_changing_their_roles(array $roles): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff($gym, $roles);
        $target = $this->staff($gym, ['owner']);
        $original = $target->fresh()->getAttributes();
        $this->actingAs($actor);

        $this->get(route('user.edit', ['locale' => 'en', 'id' => $target->id]))->assertForbidden();
        $this->patchJson(route('user.update', ['locale' => 'en', 'id' => $target->id]), [
            ...$this->payload($target->email, ['owner']),
            'password' => 'replaced-password',
            'password_confirmation' => 'replaced-password',
        ])->assertForbidden();

        $this->assertSame($original, $target->fresh()->getAttributes());
        $this->assertTrue($target->fresh()->hasRole('owner'));
    }

    public static function gymManagers(): array
    {
        return [
            'admin' => [['admin']],
            'super admin' => [['super_admin']],
            'sales manager' => [['sales_manager']],
            'manager with admin role' => [['manager', 'admin']],
        ];
    }

    public function test_admin_can_assign_a_role_available_in_the_staff_form(): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff($gym, ['admin']);
        $this->actingAs($actor);

        $this->postJson(route('user.store', ['locale' => 'en']), [
            ...$this->payload('new-staff@example.test', ['trainer', 'manager']),
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertRedirect();

        $created = User::query()->where('email', 'new-staff@example.test')->sole();
        $this->assertSame($gym->id, $created->gym_id);
        $this->assertEqualsCanonicalizing(['trainer', 'manager'], $created->getRoleNames()->all());
    }

    public function test_an_unavailable_existing_role_can_be_retained_but_cannot_be_added_or_removed(): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff($gym, ['admin']);
        $target = $this->staff($gym, ['super_admin']);
        $other = $this->staff($gym, ['trainer']);
        $this->actingAs($actor);

        $this->patchJson(route('user.update', ['locale' => 'en', 'id' => $target->id]),
            $this->payload($target->email, ['super_admin', 'manager']),
        )->assertRedirect();
        $this->assertSame('Updated employee', $target->fresh()->name);
        $this->assertEqualsCanonicalizing(['super_admin', 'manager'], $target->fresh()->getRoleNames()->all());

        $this->patchJson(route('user.update', ['locale' => 'en', 'id' => $target->id]),
            $this->payload($target->email, ['manager']),
        )->assertForbidden();
        $this->patchJson(route('user.update', ['locale' => 'en', 'id' => $other->id]),
            $this->payload($other->email, ['super_admin']),
        )->assertForbidden();

        $this->assertEqualsCanonicalizing(['super_admin', 'manager'], $target->fresh()->getRoleNames()->all());
        $this->assertSame(['trainer'], $other->fresh()->getRoleNames()->all());
    }

    #[DataProvider('invalidRoles')]
    public function test_invalid_role_values_are_rejected_without_writes(array $roles): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff($gym, ['admin']);
        $target = $this->staff($gym, ['trainer']);
        $original = $target->fresh()->getAttributes();

        $this->actingAs($actor)->patchJson(route('user.update', ['locale' => 'en', 'id' => $target->id]),
            $this->payload($target->email, $roles),
        )->assertUnprocessable();

        $this->assertSame($original, $target->fresh()->getAttributes());
        $this->assertSame(['trainer'], $target->fresh()->getRoleNames()->all());
    }

    public static function invalidRoles(): array
    {
        return [
            'numeric role ID' => [[8]],
            'role ID as string' => [['8']],
            'nested payload' => [[['name' => 'owner']]],
            'unknown role' => [['missing-role']],
            'duplicate role' => [['trainer', 'trainer']],
            'empty selection' => [[]],
        ];
    }

    public function test_platform_owner_can_explicitly_grant_owner(): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff(null, ['owner']);
        $target = $this->staff($gym, ['trainer']);

        $this->actingAs($actor)->patchJson(route('user.update', ['locale' => 'en', 'id' => $target->id]), [
            ...$this->payload($target->email, ['owner']),
            'gym_id' => $gym->id,
        ])->assertRedirect();

        $this->assertTrue($target->fresh()->hasRole('owner'));
    }

    public function test_direct_service_calls_cannot_bypass_role_assignment_authorization(): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = $this->staff($gym, ['admin']);
        $target = $this->staff($gym, ['trainer']);
        $original = $target->fresh()->getAttributes();
        $this->actingAs($actor);

        try {
            app(UserService::class)->update($target->id, UserDTO::fromArray(
                $this->payload($target->email, ['owner']),
            ));
            $this->fail('Direct service call must reject platform role escalation.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame($original, $target->fresh()->getAttributes());
        $this->assertSame(['trainer'], $target->fresh()->getRoleNames()->all());
    }

    private function staff(?Gym $gym, array $roles): User
    {
        $user = User::factory()->create(['gym_id' => $gym?->id, 'active' => true]);
        $user->assignRole($roles);

        return $user;
    }

    private function payload(string $email, array $roles): array
    {
        return [
            'name' => 'Updated employee',
            'surname' => 'Employee',
            'email' => $email,
            'roles' => $roles,
            'active' => true,
        ];
    }
}
