<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymModule;
use App\Models\Role;
use App\Models\User;
use App\Services\Gyms\GymModuleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GymModuleReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_gym_creation_and_reading_settings_do_not_enable_any_modules(): void
    {
        $gym = Gym::query()->create(['name' => 'SPITAK gym']);
        $states = app(GymModuleService::class)->statesForGym($gym->id);
        $this->assertCount(15, $states);
        $this->assertNotContains(true, $states);
        $this->assertArrayNotHasKey('platform', $states);
        $this->assertDatabaseCount('gym_modules', 0);
    }

    public function test_imported_settings_are_isolated_by_local_gym_and_require_dependencies(): void
    {
        $gym = Gym::query()->create(['name' => 'First gym']);
        $otherGym = Gym::query()->create(['name' => 'Second gym']);
        foreach (['members', 'memberships', 'sales_reports'] as $key) {
            $gym->moduleSettings()->create(['module_key' => $key, 'enabled' => true]);
        }
        $service = app(GymModuleService::class);
        $this->assertTrue($service->enabledForGym($gym->id, 'sales_reports'));
        $this->assertFalse($service->enabledForGym($otherGym->id, 'sales_reports'));
        $this->assertFalse($service->enabledForGym($gym->id, 'platform'));
        $this->assertFalse($service->enabledForGym($gym->id, 'unknown'));
        GymModule::query()->where('module_key', 'members')->firstOrFail()->update(['enabled' => false]);
        $this->assertFalse($service->enabledForGym($gym->id, 'sales_reports'));
    }

    public function test_module_flags_do_not_enforce_access_or_allow_generic_mutations(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $setting = $gym->moduleSettings()->create(['module_key' => 'staff', 'enabled' => false]);
        $role = Role::query()->create(['name' => 'owner', 'guard_name' => 'web', 'g_name' => 'owner']);
        $owner = User::factory()->create(['active' => true]);
        $owner->assignRole($role);
        $this->actingAs($owner)->get('/en/user/list')->assertOk();
        $this->patchJson('/tables/gym-modules/'.$setting->id.'/toggle-active')->assertNotFound();
        $this->deleteJson('/tables/gym-modules/'.$setting->id)->assertNotFound();
        $this->assertFalse($setting->refresh()->enabled);
        $this->assertDatabaseCount('gym_modules', 1);
    }

    public function test_deleted_gyms_do_not_expose_saved_settings(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $setting = $gym->moduleSettings()->create(['module_key' => 'finance', 'enabled' => true]);
        $gym->delete();
        $this->assertDatabaseHas('gym_modules', ['id' => $setting->id]);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(GymModuleService::class)->statesForGym($gym->id);
    }
}
