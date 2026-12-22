<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymModule;
use App\Models\Person;
use App\Models\EntryCode;
use App\Models\EntryPermission;
use App\Models\User;
use App\Services\Access\GymRoleDraftService;
use App\Services\Access\GymRolePublicationService;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use App\Models\MembershipSale;
use App\Models\MembershipPlanPayment;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class MembershipAccessTest extends TestCase
{
    use RefreshDatabase;
    private Gym $gym;
    private Gym $other;
    private User $super;
    private User $actor;
    private User $owner;
    private Person $person;
    private Person $foreign;

    private User $seller;
    private \App\Models\MembershipPlan $plan;
    private \App\Models\PaymentMethod $cash;
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Bus::fake();
        config()->set(['sync.enabled' => false, 'permission.teams' => false]);
        $this->seed(RoleSeeder::class);
        $this->gym = Gym::query()->create(['name' => 'Membership gym']);
        $this->other = Gym::query()->create(['name' => 'Other gym']);
        $this->owner = User::factory()->create(['gym_id' => null, 'active' => true]);
        $this->owner->assignRole('owner');
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            foreach (['members', 'memberships'] as $module) GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => $module, 'enabled' => true]);
        }
        $this->maintenance(true);
        config()->set('permission.teams', true);
        app(PermissionRegistrar::class)->teams = true;
        foreach ([$this->gym, $this->other] as $gym) {
            $publisher = app(GymRolePublicationService::class);
            $publisher->publish($gym->uuid, $publisher->plan($gym->uuid)['fingerprint']);
        }
        $this->super = $this->employee('super_admin');
        $this->actor = $this->employee('admin');
        $this->person = Person::query()->create($this->payload());
        $this->person->gyms()->attach($this->gym->id);
        $this->foreign = Person::query()->create([...$this->payload(), 'name' => 'Foreign']);
        $this->foreign->gyms()->attach($this->other->id);
        $this->maintenance(false);
        $this->seller = $this->employee('sales_manager');
        $category = \App\Models\MembershipCategory::query()->create(['gym_id' => $this->gym->id, 'slug' => 'monthly']);
        $this->plan = \App\Models\MembershipPlan::query()->create([
            'gym_id' => $this->gym->id, 'membership_category_id' => $category->id,
            'price' => 100, 'price_value' => 10,
            'duration_type' => 'month', 'duration_value' => 1, 'active' => true,
        ]);
        $this->cash = \App\Models\PaymentMethod::query()->create(['slug' => 'cash']);
        $this->actingAs($this->actor);
    }

    protected function tearDown(): void
    {
        config()->set('permission.teams', false);
        app(PermissionRegistrar::class)->teams = false;
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        parent::tearDown();
    }


    public function test_direct_routes_without_grants_fail_before_validation_or_money_writes(): void
    {
        foreach ([['GET', '/en/membership-sale/list'], ['GET', '/en/membership-sale/create/'.$this->person->id],
            ['POST', '/en/membership-sale/store/'.$this->person->id], ['GET', '/en/membership-plan/list'],
            ['POST', '/en/membership-plan/store'], ['GET', '/en/membership-category/']] as [$method, $url]) {
            $this->json($method, $url)->assertForbidden();
        }
        $this->assertDatabaseCount('membership_sales', 0);
        $this->assertDatabaseCount('membership_plan_payments', 0);
        $this->assertDatabaseCount('hdm_operations', 0);
    }

    public function test_sale_without_payment_right_rejects_computed_full_payment_and_accepts_debt_only(): void
    {
        $this->grant(['memberships.sell']);
        $this->get('/en/membership-sale/create/'.$this->person->id)->assertOk();
        $this->postJson($this->storeUrl(), $this->salePayload())->assertForbidden();
        // Full payment is computed from the tariff even if no amount was submitted.
        $data = $this->salePayload(); unset($data['amount']);
        $this->postJson($this->storeUrl(), $data)->assertForbidden();
        $this->assertDatabaseCount('membership_sales', 0);
        $this->assertDatabaseCount('person_memberships', 0);
        $this->assertDatabaseCount('membership_plan_payments', 0);
        $sale = $this->debtSale();
        $this->assertSame('unpaid', $sale->payment_status);
        $this->assertDatabaseCount('membership_plan_payments', 0);
        $this->get('/en/membership-sale/list')->assertForbidden();
        $this->postJson('/en/membership-sale/payments/'.$sale->id, $this->paymentPayload())->assertForbidden();
    }

    public function test_payment_right_is_independent_from_selling_refunding_and_editing(): void
    {
        $this->grant(['memberships.sell']); $sale = $this->debtSale();
        $this->grant(['memberships.payments.create']);
        $this->get('/en/membership-sale/payments/'.$sale->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('membershipCapabilities.pay', true)->where('membershipCapabilities.refund', false)->etc());
        $this->postJson('/en/membership-sale/payments/'.$sale->id, $this->paymentPayload())->assertCreated();
        $this->assertSame('paid', $sale->fresh()->payment_status);
        $this->assertEquals(100, MembershipPlanPayment::query()->where('membership_sale_id', $sale->id)->sum('amount'));
        foreach ([['POST', 'refunds'], ['POST', 'cancel'], ['PATCH', 'update'], ['DELETE', '']] as [$method, $action]) {
            $url = '/en/membership-sale/'.($action ? $action.'/' : '').$sale->id;
            $this->json($method, $url, [])->assertForbidden();
        }
        $this->postJson($this->storeUrl(), $this->salePayload())->assertForbidden();
    }

    public function test_list_and_profile_are_independent_and_profile_hides_disabled_memberships(): void
    {
        $this->grant(['memberships.sell']); $sale = $this->debtSale();
        $this->grant(['memberships.view']);
        $this->get('/en/membership-sale/list')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('membershipSales.data', 1)->missing('membershipSales.data.0.person.passport_series')->missing('people.0.passport_series')->etc());
        $this->get('/en/membership-sale/payments/'.$sale->id)->assertForbidden();
        $this->grant(['memberships.profile.view']);
        $this->get('/en/membership-sale/list')->assertForbidden();
        $this->get('/en/membership-sale/payments/'.$sale->id)->assertOk();
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'memberships')->update(['enabled' => false]);
        $this->get('/en/membership-sale/payments/'.$sale->id)->assertForbidden();
    }

    public function test_refund_requires_its_own_right_and_termination_requires_both_cancel_and_refund(): void
    {
        $this->grant(['memberships.sell', 'memberships.payments.create']);
        $this->postJson($this->storeUrl(), $this->salePayload())->assertCreated();
        $sale = MembershipSale::query()->sole(); $payment = $sale->payments()->sole();
        $refund = ['parent_payment_id' => $payment->id, 'is_full_refund' => true, 'amount' => 100,
            'payment_method_id' => $this->cash->id, 'is_hdm' => true];
        $this->postJson('/en/membership-sale/refunds/'.$sale->id, $refund)->assertForbidden();
        $this->grant(['memberships.cancel']);
        $this->postJson('/en/membership-sale/terminate/'.$sale->id, [])->assertForbidden();
        $this->postJson('/en/membership-sale/terminate/'.$sale->id.'/resume', [])->assertForbidden();
        $this->grant(['memberships.refund']);
        $this->postJson('/en/membership-sale/refunds/'.$sale->id, $refund)->assertCreated();
        $this->assertDatabaseHas('membership_plan_payments', ['membership_sale_id' => $sale->id, 'type' => 'refund', 'amount' => 100]);
        $this->postJson('/en/membership-sale/cancel/'.$sale->id, [])->assertForbidden();
    }

    public function test_discount_and_foreign_gym_cannot_be_bypassed_with_sale_permission(): void
    {
        $this->grant(['memberships.sell', 'memberships.payments.create']);
        $this->postJson($this->storeUrl(), [...$this->salePayload(), 'apply_discount' => true, 'discount_type' => 'percent', 'discount_value' => 10])->assertForbidden();
        $this->postJson('/en/membership-sale/store/'.$this->foreign->id, $this->salePayload())->assertForbidden();
        $this->grant(config('access.modules.memberships.permissions'));
        \App\Models\MembershipPlan::query()->whereKey($this->plan->id)->update(['gym_id' => $this->other->id]);
        $this->patchJson('/tables/membership-plans/'.$this->plan->id.'/toggle-active')->assertForbidden();
        $this->deleteJson('/tables/membership-plans/'.$this->plan->id)->assertForbidden();
        $this->assertTrue($this->plan->fresh()->active);
        $this->assertDatabaseCount('membership_sales', 0);
    }

    public function test_editor_offers_payment_right_without_assigning_it_and_save_publishes_it(): void
    {
        $this->actingAs($this->super)->get('/en/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('permissions', 70)->where('permissions', fn ($p) => collect($p)->contains('key', 'memberships.payments.create'))->etc());
        $this->assertFalse(app(\App\Services\MembershipSales\MembershipAccessService::class)->capabilities($this->actor)['pay']);
        $this->grant(['memberships.payments.create']);
        $this->assertTrue(app(\App\Services\MembershipSales\MembershipAccessService::class)->capabilities($this->actor)['pay']);
        $this->grant([]);
        $this->assertFalse(app(\App\Services\MembershipSales\MembershipAccessService::class)->capabilities($this->actor)['pay']);
    }

    public function test_existing_hdm_callback_can_finish_after_payment_permission_and_module_are_revoked(): void
    {
        $this->grant(['memberships.sell', 'memberships.payments.create']);
        $this->postJson($this->storeUrl(), $this->salePayload())->assertCreated();
        $sale = MembershipSale::query()->sole(); $payment = $sale->payments()->sole();
        $device = \App\Models\HdmConfig::query()->create(['gym_id' => $this->gym->id,
            'name' => 'Test', 'ip' => '127.0.0.1', 'port' => 8080, 'dep' => 1, 'password' => 'test', 'status' => true]);
        $operation = $payment->hdmOperations()->create(['hdm_config_id' => $device->id,
            'user_id' => $this->actor->id, 'transaction_type' => 'sale', 'status' => 'pending']);
        $this->grant([]);
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'memberships')->update(['enabled' => false]);
        $this->postJson('/en/hdm/update-operation-status', ['operation_id' => $operation->id,
            'status' => 'success', 'response' => ['test' => true]])->assertOk();
        $this->assertSame('success', $operation->fresh()->status);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->postJson('/en/membership-sale/payments/'.$sale->id, $this->paymentPayload())->assertForbidden();
        $this->assertDatabaseCount('membership_plan_payments', 1);
    }

    public function test_plan_management_cannot_reference_another_gyms_category_or_trainer(): void
    {
        $this->grant(['membership_plans.manage']);
        $category = \App\Models\MembershipCategory::query()->create(['gym_id' => $this->other->id, 'slug' => 'other']);
        $this->postJson('/en/membership-plan/store', ['membership_category_id' => $category->id])->assertForbidden();
        $this->seller->forceFill(['gym_id' => $this->other->id])->save();
        $this->putJson('/en/membership-plan/update/'.$this->plan->id, ['trainers' => [['trainer_id' => $this->seller->id]]])->assertForbidden();
        $this->assertDatabaseCount('membership_plans', 1);
    }

    public function test_all_sale_actions_reject_direct_requests_without_their_permission(): void
    {
        $this->grant(['memberships.sell']); $sale = $this->debtSale();
        $this->grant([]);
        foreach ([['GET','edit/ID'], ['PATCH','update/ID'], ['DELETE','ID'], ['GET','payments/ID'],
            ['POST','payments/ID'], ['POST','payments/ID/hdm/999/retry'], ['POST','payments/ID/hdm/999/check'],
            ['POST','payments/ID/card/999/resolve'], ['POST','reminders/ID'], ['GET','guests/ID'],
            ['GET','guests/ID/lookup'], ['POST','guests/ID'], ['GET','freezes/ID'], ['POST','freezes/ID'],
            ['POST','freezes/ID/999/cancel'], ['GET','change-trainer/ID'], ['PATCH','change-trainer/ID'],
            ['POST','refunds/ID'], ['POST','terminate/ID'], ['POST','terminate/ID/resume'], ['POST','cancel/ID']] as [$verb,$path]) {
            $this->json($verb, '/en/membership-sale/'.str_replace('ID', $sale->id, $path), [])->assertForbidden();
        }
        foreach ([['GET',''], ['GET','/pdf/999'], ['POST','/reissue'], ['POST','/retry/999']] as [$verb,$suffix]) {
            $this->json($verb, '/en/sale-contract/sale/'.$sale->id.$suffix, [])->assertForbidden();
        }
        $this->assertDatabaseCount('membership_plan_payments', 0);
        $this->assertDatabaseCount('hdm_operations', 0);
        $this->assertDatabaseCount('membership_sales', 1);
    }


    public function test_seller_assignment_follows_plan_permission_and_stored_gym_roles(): void
    {
        $this->grant(['memberships.sell']);
        $this->assertFalse($this->actor->canAssignMembershipSellers());
        $this->grant(['membership_plans.manage']);
        $this->assertTrue($this->actor->canAssignMembershipSellers());
        $manager = $this->employee('manager');
        $foreign = User::factory()->create(['gym_id' => $this->other->id, 'active' => true]);
        $foreignRole = DB::table('roles')->where('name', 'sales_manager')
            ->where('team_id', $this->other->id)->value('id');
        DB::table('model_has_roles')->insert(['role_id' => $foreignRole,
            'model_type' => $foreign->getMorphClass(), 'model_id' => $foreign->id, 'team_id' => $this->other->id]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($this->other->id);
        $this->assertSame([$this->seller->id, $manager->id], User::query()
            ->membershipSellers($this->gym->id)->orderBy('id')->pluck('id')->all());
        $this->assertTrue($this->seller->hasMembershipSellerRole());
        $this->assertTrue($manager->hasMembershipSellerRole());
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $this->get('/en/membership-plan/create')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('sellerOptions', 2)
            ->where('sellerOptions', fn ($rows) => collect($rows)->pluck('uuid')->sort()->values()->all()
                === collect([$this->seller->uuid, $manager->uuid])->sort()->values()->all())
            ->etc());
        $this->assertTrue($this->owner->canAssignMembershipSellers());
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'memberships')->update(['enabled' => false]);
        $this->assertFalse($this->actor->canAssignMembershipSellers());
        $this->get('/en/membership-plan/create')->assertForbidden();
    }

    public function test_seller_allowlist_checks_the_actor_and_cannot_be_bypassed_with_a_commission_recipient(): void
    {
        $otherSeller = $this->employee('sales_manager');
        $draft = $this->draft();
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id,
            $draft['version'], ['sales_manager' => [...$draft['roles']['sales_manager']['permissions'], 'memberships.sell']], $draft['uuid']);
        $this->plan->update(['allowed_seller_uuids' => [$otherSeller->uuid]]);
        $this->actingAs($this->seller);
        $debt = [...$this->salePayload(), 'sales_manager_id' => $otherSeller->id,
            'stay_debt' => true, 'is_full_payment' => false, 'amount' => 0, 'payment_method_id' => null,
            'reminder_scheduled_at' => now()->addDays(2)->toDateTimeString(),
            'reminder_recipient_ids' => [$this->super->id]];
        $this->get('/en/membership-sale/create/'.$this->person->id)->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('membershipPlans', 0)->etc());
        $this->postJson($this->storeUrl(), $debt)->assertUnprocessable()
            ->assertJsonValidationErrors('membership_plan_id');
        $this->assertDatabaseCount('membership_sales', 0);
        $this->assertDatabaseCount('membership_plan_payments', 0);
        $this->plan->update(['allowed_seller_uuids' => [$this->seller->uuid]]);
        $this->postJson($this->storeUrl(), $debt)->assertCreated();
        $this->assertDatabaseCount('membership_sales', 1);
        $this->assertDatabaseCount('membership_plan_payments', 0);
    }

    public function test_deleted_contact_owner_remains_visible_in_its_gym_without_an_ambient_team(): void
    {
        $note = app(\App\Services\MembershipSales\ContactNoteOwnershipService::class)
            ->create($this->seller, '099123456', 'Retained history');
        $this->seller->delete();
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->other->id);
        $this->assertSame([$this->seller->id], User::withTrashed()->membershipSellers($this->gym->id)->pluck('id')->all());
        $this->person->forceFill(['phone' => '37499123456'])->save();
        $resolver = app(\App\Services\MembershipSales\ContactNoteOwnerResolver::class);
        $result = $resolver->forPerson($this->person, $this->gym->id);
        $this->assertNull($result['owner']);
        $this->assertTrue($result['formerOwnerDeleted']);
        $this->assertSame(['owner' => null, 'formerOwnerDeleted' => false],
            $resolver->forPerson($this->person, $this->other->id));
        $this->assertSame($this->seller->id, $note->fresh()->user_id);
        $this->assertSame('Retained history', $note->fresh()->note);
    }

    private function salePayload(): array
    {
        return ['membership_plan_id' => $this->plan->id, 'sales_manager_id' => $this->seller->id,
            'start_date' => now()->toDateString(), 'is_hdm' => true, 'is_full_payment' => true,
            'amount' => 100, 'payment_method_id' => $this->cash->id];
    }
    private function paymentPayload(): array
    {
        return ['is_full_payment' => true, 'amount' => 100, 'is_hdm' => true, 'payment_method_id' => $this->cash->id];
    }
    private function storeUrl(): string { return '/en/membership-sale/store/'.$this->person->id; }
    private function debtSale(): MembershipSale
    {
        $this->postJson($this->storeUrl(), [...$this->salePayload(), 'stay_debt' => true,
            'is_full_payment' => false, 'amount' => 0, 'payment_method_id' => null,
            'reminder_scheduled_at' => now()->addDays(2)->toDateTimeString(), 'reminder_recipient_ids' => [$this->super->id]])->assertCreated();
        return MembershipSale::query()->latest('id')->firstOrFail();
    }
    private function employee(string $role): User
    {
        $u = User::factory()->create(['gym_id' => $this->gym->id, 'active' => true]);
        $id = DB::table('roles')->where('name', $role)->where('team_id', $this->gym->id)->where('guard_name', 'web')->value('id');
        DB::table('model_has_roles')->insert(['role_id' => $id, 'model_type' => $u->getMorphClass(), 'model_id' => $u->id, 'team_id' => $this->gym->id]);
        return $u;
    }

    private function grant(array $permissions): void
    {
        $draft = $this->draft();
        $kept = array_values(array_filter($draft['roles']['admin']['permissions'], fn ($p) => ! in_array($p, config('access.modules.memberships.permissions'), true)));
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'], ['admin' => [...$kept, ...$permissions]], $draft['uuid']);
    }

    private function draft(): array
    {
        return app(\App\Support\Access\GymRoleDraftSnapshot::class)->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole());
    }

    private function payload(): array
    {
        return ['name' => 'Client', 'surname' => 'Test', 'type' => 'visitor', 'birth_date' => '1990-01-01'];
    }

    private function maintenance(bool $active): void
    {
        $mode = Mockery::mock(MaintenanceMode::class);
        $mode->shouldReceive('active')->andReturn($active);
        $this->app->instance(MaintenanceMode::class, $mode);
    }
}
