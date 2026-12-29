<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\MembershipCategory;
use App\Models\MembershipPlan;
use App\Models\Role;
use App\Models\User;
use App\Repositories\Trainer\TrainerRepository;
use App\Repositories\Users\UserRepository;
use App\Services\MembershipSales\MembershipSaleService;
use App\Services\Trainer\TrainerService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class TrainerRoleIdentityTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;
    private User $actor;
    private User $trainer;
    private User $inactive;
    private User $foreign;
    private User $nonTrainer;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('sync.enabled', false);

        Role::query()->forceCreate(['id' => 7, 'name' => 'accountant', 'guard_name' => 'web', 'g_name' => 'super_admin']);
        Role::query()->forceCreate(['id' => 42, 'name' => 'trainer', 'guard_name' => 'web', 'g_name' => 'super_admin']);
        Role::query()->create(['name' => 'admin', 'guard_name' => 'web', 'g_name' => 'super_admin']);
        $apiRole = Role::query()->create(['name' => 'trainer', 'guard_name' => 'api', 'g_name' => 'super_admin']);
        $this->gym = Gym::query()->create(['name' => 'Assigned gym']);
        $otherGym = Gym::query()->create(['name' => 'Other gym']);
        $this->actor = $this->staff($this->gym, 'admin');
        $this->trainer = $this->staff($this->gym, 'trainer');
        $this->trainer->assignRole('admin');
        $this->inactive = $this->staff($this->gym, 'trainer', false);
        $this->foreign = $this->staff($otherGym, 'trainer');
        $this->nonTrainer = $this->staff($this->gym, 'accountant');
        $apiTrainer = User::factory()->create(['gym_id' => $this->gym->id, 'active' => true]);
        $apiTrainer->roles()->attach($apiRole);
        $this->actingAs($this->actor);
    }

    public function test_trainer_lists_use_role_identity_and_keep_the_assigned_gym_scope(): void
    {
        $expected = [$this->trainer->id, $this->inactive->id];
        $repository = app(TrainerRepository::class);

        $this->assertSame(42, $this->trainer->roles()->where('name', 'trainer')->sole()->id);
        $this->assertEqualsCanonicalizing($expected, $repository->paginateForUser($this->actor)->getCollection()->modelKeys());
        $this->assertEqualsCanonicalizing($expected, app(UserRepository::class)->getTrainersWithSchedulesByGymId()->modelKeys());
        $this->assertSame($this->trainer->id, $repository->findTrainerById($this->trainer->id)->id);

        $this->expectException(ModelNotFoundException::class);
        $repository->findTrainerById($this->nonTrainer->id);
    }

    public function test_sale_options_preserve_the_difference_between_filter_and_active_trainer_lists(): void
    {
        $service = app(MembershipSaleService::class);

        $this->assertEqualsCanonicalizing(
            [$this->trainer->id, $this->inactive->id],
            $service->filterOptions()['trainers']->modelKeys(),
        );
        $this->assertSame([$this->trainer->id], $service->formOptions()['trainers']->modelKeys());
    }

    public function test_platform_owner_keeps_cross_gym_trainer_visibility(): void
    {
        $ownerRole = Role::query()->create(['name' => 'owner', 'guard_name' => 'web', 'g_name' => 'owner']);
        $this->actor->assignRole($ownerRole);
        $expected = [$this->trainer->id, $this->inactive->id, $this->foreign->id];

        $this->assertEqualsCanonicalizing($expected, app(TrainerRepository::class)->paginateForUser($this->actor)->getCollection()->modelKeys());
        $this->assertEqualsCanonicalizing($expected, app(MembershipSaleService::class)->filterOptions()['trainers']->modelKeys());
    }

    public function test_profile_and_salary_pages_resolve_a_trainer_with_a_different_role_id(): void
    {
        $service = app(TrainerService::class);

        $this->assertSame($this->trainer->id, $service->profileData($this->trainer->id)['trainer']->id);
        $this->assertSame($this->trainer->id, $service->salaryPageData($this->trainer->id)['trainer']->id);
    }

    #[DataProvider('inaccessibleTrainerPages')]
    public function test_trainer_pages_reject_foreign_trainers_and_users_holding_role_seven(string $method, string $target): void
    {
        $this->expectException(ModelNotFoundException::class);
        app(TrainerService::class)->{$method}($this->{$target}->id);
    }

    public static function inaccessibleTrainerPages(): array
    {
        return [
            'foreign profile' => ['profileData', 'foreign'],
            'foreign salary' => ['salaryPageData', 'foreign'],
            'non trainer profile' => ['profileData', 'nonTrainer'],
            'non trainer salary' => ['salaryPageData', 'nonTrainer'],
        ];
    }

    public function test_sale_resolves_a_real_trainer_and_rejects_a_non_trainer_attached_to_the_same_plan(): void
    {
        $category = MembershipCategory::query()->create(['gym_id' => $this->gym->id, 'slug' => 'personal']);
        $plan = MembershipPlan::query()->create([
            'membership_category_id' => $category->id, 'gym_id' => $this->gym->id,
            'price' => 10000, 'duration_type' => 'month', 'duration_value' => 1, 'active' => true,
        ]);
        $plan->trainers()->attach([
            $this->trainer->id => ['price_type' => 'fixed', 'price_value' => 1000, 'total_price' => 1000],
            $this->nonTrainer->id => ['price_type' => 'fixed', 'price_value' => 1000, 'total_price' => 1000],
        ]);
        $method = new ReflectionMethod(MembershipSaleService::class, 'getTrainer');
        $service = app(MembershipSaleService::class);
        $resolved = $method->invoke($service, $this->trainer->id, $this->actor, $this->gym->id, $plan);
        $this->assertSame($this->trainer->id, $resolved->id);

        $this->expectException(ModelNotFoundException::class);
        $method->invoke($service, $this->nonTrainer->id, $this->actor, $this->gym->id, $plan);
    }

    public function test_trainer_query_without_a_registered_trainer_role_returns_an_empty_list(): void
    {
        Role::query()->where('name', 'trainer')->delete();

        $this->assertSame([], app(TrainerRepository::class)->paginateForUser($this->actor)->items());
        $this->assertSame([], app(UserRepository::class)->getTrainersWithSchedulesByGymId()->all());
    }

    private function staff(Gym $gym, string $role, bool $active = true): User
    {
        $user = User::factory()->create(['gym_id' => $gym->id, 'active' => $active]);
        $user->assignRole($role);

        return $user;
    }
}
