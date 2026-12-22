<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\HdmConfig;
use App\Models\HdmCashier;
use App\Models\GymModule;
use App\Models\User;
use App\Services\Access\GymRoleDraftService;
use App\Services\Access\GymRolePublicationService;
use App\Support\Access\GymRoleDraftSnapshot;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HdmOwnerAccessTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;
    private Gym $other;
    private User $owner;
    private User $super;
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Bus::fake();
        config()->set(['sync.enabled' => false, 'permission.teams' => false]);
        $this->seed(RoleSeeder::class);
        $this->gym = Gym::query()->create(['name' => 'Manual sync gym']);
        $this->other = Gym::query()->create(['name' => 'Other sync gym']);
        $this->owner = User::factory()->create(['gym_id' => null, 'active' => true]);
        $this->owner->assignRole('owner');
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            foreach (['staff', 'synchronization'] as $module) GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => $module, 'enabled' => true]);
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
        $this->maintenance(false);
        $this->actingAs($this->actor);
    }

    protected function tearDown(): void
    {
        config()->set('permission.teams', false);
        app(PermissionRegistrar::class)->teams = false;
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        parent::tearDown();
    }




    public function test_every_non_owner_role_is_denied_all_configuration_and_cashier_routes_without_writes(): void
    {
        [$config, $cashier] = $this->fixture();
        $cases = [
            ['get', '/en/hdm-configurations'], ['get', '/en/hdm-configurations/create'],
            ['post', '/en/hdm-configurations'], ['get', '/en/hdm-configurations/'.$config->id.'/edit'],
            ['put', '/en/hdm-configurations/'.$config->id], ['patch', '/en/hdm-configurations/'.$config->id.'/status'],
            ['delete', '/en/hdm-configurations/'.$config->id], ['post', '/en/hdm-configurations/'.$config->id.'/cashiers'],
            ['put', '/en/hdm-configurations/'.$config->id.'/cashiers/'.$cashier->id],
            ['delete', '/en/hdm-configurations/'.$config->id.'/cashiers/'.$cashier->id],
        ];
        $before = $this->hdmState();
        foreach (['founder', 'super_admin', 'admin', 'sales_manager', 'manager', 'accountant', 'trainer', 'cleaner'] as $role) {
            $this->actingAs($this->employee($role));
            foreach ($cases as [$method, $path]) $this->{$method.'Json'}($path)->assertForbidden();
        }
        $this->assertSame($before, $this->hdmState());
        Bus::assertNothingDispatched();
    }

    public function test_active_platform_owner_can_read_and_manage_hdm_across_gyms_in_scoped_mode(): void
    {
        [$own] = $this->fixture(); [$foreign] = $this->fixture($this->other);
        $this->actingAs($this->owner)->get('/en/hdm-configurations')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('configs.total', 2)->where('canManage', true)->etc());
        foreach ([$own, $foreign] as $config) {
            $this->get('/en/hdm-configurations/'.$config->id.'/edit')->assertOk()->assertInertia(fn (Assert $p) => $p
                ->where('canManage', true)->missing('config.password')->missing('config.cashiers.0.pin')->etc());
            $this->patch('/en/hdm-configurations/'.$config->id.'/status')->assertRedirect();
            $this->assertFalse($config->refresh()->status);
        }
        $this->get('/en/hdm-configurations/create')->assertOk();
        $payload=['gym_id'=>$this->other->id,'name'=>'Owner config','ip'=>'127.0.0.2','port'=>6000,'dep'=>1,'password'=>'device-secret','status'=>true];
        $this->post('/en/hdm-configurations',$payload)->assertRedirect();
        $created=HdmConfig::query()->where('name','Owner config')->sole();
        $this->put('/en/hdm-configurations/'.$created->id,[...$payload,'name'=>'Updated owner config'])->assertRedirect();
        $this->assertSame('Updated owner config',$created->refresh()->name);
        $this->delete('/en/hdm-configurations/'.$created->id)->assertRedirect();
        $this->assertSoftDeleted('hdm_configs',['id'=>$created->id]);
    }

    public function test_cached_owner_removal_is_rejected_by_controller_and_each_form_request(): void
    {
        [$config] = $this->fixture();
        $this->actingAs($this->owner); $this->owner->load('roles');
        DB::table('model_has_roles')->where('model_id',$this->owner->id)->where('model_type',$this->owner->getMorphClass())->delete();
        try {
            app(\App\Http\Controllers\Hdm\HdmConfigurationController::class)->index();
            $this->fail('Cached owner relation must not authorize configuration reads.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403,$e->getStatusCode()); }
        foreach (['StoreHdmConfigRequest','UpdateHdmConfigRequest','StoreHdmCashierRequest','UpdateHdmCashierRequest'] as $name) {
            $class='App\\Http\\Requests\\Hdm\\'.$name;
            $request=$class::create('/','POST'); $request->setUserResolver(fn()=>$this->owner);
            $this->assertFalse($request->authorize());
        }
        $this->get('/en/hdm-configurations/'.$config->id.'/edit')->assertForbidden();
    }

    public function test_inactive_owner_and_forged_cached_owner_relation_never_authorize_settings(): void
    {
        [$config] = $this->fixture();
        $this->actor->setRelation('roles',$this->owner->roles()->get());
        $this->actingAs($this->actor);
        try {
            app(\App\Http\Controllers\Hdm\HdmConfigurationController::class)->edit('en',$config);
            $this->fail('Forged owner relation must not authorize configuration reads.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403,$e->getStatusCode()); }
        $this->actingAs($this->owner);
        DB::table('users')->where('id',$this->owner->id)->update(['active'=>false]);
        $this->get('/en/hdm-configurations')->assertForbidden();
        $this->postJson('/en/hdm-configurations',[])->assertForbidden();
    }

    private function fixture(?Gym $gym=null): array
    {
        $gym ??= $this->gym;
        $config=HdmConfig::query()->create(['gym_id'=>$gym->id,'name'=>'Register-'.$gym->id,'ip'=>'127.0.0.1','port'=>6000,
            'dep'=>1,'password'=>'device-secret','status'=>true]);
        $cashier=HdmCashier::query()->create(['gym_id'=>$gym->id,'hdm_config_id'=>$config->id,'user_id'=>$this->employee('admin',$gym)->id,
            'name'=>'Cashier','login'=>'main','pin'=>'1234','status'=>true]);
        return [$config,$cashier];
    }

    private function hdmState(): string
    {
        return json_encode(array_map(fn($t)=>DB::table($t)->get(),['hdm_configs','hdm_cashiers','hdm_operations']),JSON_THROW_ON_ERROR);
    }
    private function employee(string $role, ?Gym $gym = null): User
    {
        $gym ??= $this->gym;
        $user = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $roleId = DB::table('roles')->where('team_id', $gym->id)->where('name', $role)->value('id');
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $gym->id]);
        return $user;
    }
    private function maintenance(bool $active): void
    {
        $mode = Mockery::mock(MaintenanceMode::class);
        $mode->shouldReceive('active')->andReturn($active);
        $this->app->instance(MaintenanceMode::class, $mode);
    }
}
