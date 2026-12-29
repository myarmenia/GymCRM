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
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SectionAccessTest extends TestCase
{
    use RefreshDatabase;
    private Gym $gym;
    private Gym $other;
    private User $super;
    private User $actor;
    private User $owner;
    private Person $person;
    private Person $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Bus::fake();
        config()->set(['sync.enabled' => false, 'permission.teams' => false]);
        $this->seed(RoleSeeder::class);
        $this->gym = Gym::query()->create(['name' => 'Partners gym']);
        $this->other = Gym::query()->create(['name' => 'Other gym']);
        $this->owner = User::factory()->create(['gym_id' => null, 'active' => true]);
        $this->owner->assignRole('owner');
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            foreach (array_keys(config('access.modules')) as $module) {
                if ($module !== 'platform') GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => $module, 'enabled' => true]);
            }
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
        $this->actingAs($this->actor);
    }

    protected function tearDown(): void
    {
        config()->set('permission.teams', false);
        app(PermissionRegistrar::class)->teams = false;
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        parent::tearDown();
    }

    public function test_editor_has_exactly_one_checkbox_for_each_section_and_does_not_grant_on_read(): void
    {
        $before = $this->definitions();
        $this->actingAs($this->super)->get('/en/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('permissions', 70)->where('permissions', function ($items) {
                foreach (\App\Services\Access\SectionAccessService::PERMISSIONS as $module => $key) {
                // The two coupled partner-report grants are covered by PartnerReportAccessTest.
                if (in_array($module, ['partner_reports', 'partner_invoice_settings'], true)) continue;
                    $rows = collect($items)->where('module', $module);
                    if ($rows->count() !== 1 || $rows->first()['key'] !== $key) return false;
                }
                return ! collect($items)->contains('key', 'members.notes.create');
            })->etc());
        $this->assertSame($before, $this->definitions());
        $this->assertFalse(app(\App\Services\Access\SectionAccessService::class)->capabilities($this->actor)['trainers']);
    }

    public function test_every_disabled_editor_module_blocks_direct_permission_changes_without_writes(): void
    {
        $this->actingAs($this->super);
        $draft = $this->draft();
        $permissions = app(GymRoleDraftService::class)->editorConfiguration($draft, $this->gym->id)['roles']['admin']['permissions'];
        foreach (GymRoleDraftService::EDITOR_MODULES as $module) {
            $key = app(\App\Support\Access\AccessCatalog::class)->editorPermissions($module)[0];
            $changed = in_array($key, $permissions, true) ? array_values(array_diff($permissions, [$key])) : [...$permissions, $key];
            GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', $module)->update(['enabled' => false]);
            $before = $this->definitions();
            $audit = DB::table('activity_logs')->count();
            $this->get('/en/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('moduleAvailability.'.$module.'.enabled', false)
                ->where('moduleAvailability.'.$module.'.blockedBy', [$module])->etc());
            $this->patchJson('/en/gym/'.$this->gym->id.'/roles', [
                'draft_uuid' => $draft['uuid'], 'version' => $draft['version'], 'roles' => ['admin' => $changed],
                'moduleAvailability' => [$module => ['enabled' => true]], // Submitted module state is not trusted.
            ])->assertUnprocessable()->assertJsonValidationErrors('roles.admin');
            $this->assertSame($before, $this->definitions());
            $this->assertSame($audit, DB::table('activity_logs')->count());
            GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', $module)->update(['enabled' => true]);
        }
    }

    public function test_missing_dependencies_lock_the_editor_and_reject_mixed_saves_atomically(): void
    {
        $this->actingAs($this->super);
        $draft = $this->draft();
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'members')->delete();
        $before = $this->definitions();
        $this->get('/ru/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('moduleAvailability.members.enabled', false)->where('moduleAvailability.members.blockedBy', ['members'])
            ->where('moduleAvailability.memberships.enabled', false)->where('moduleAvailability.memberships.blockedBy', ['members'])
            ->where('moduleAvailability.discounts.enabled', false)->where('moduleAvailability.discounts.blockedBy', ['members'])
            ->where('moduleAvailability.entry_reports.enabled', false)->where('moduleAvailability.entry_reports.blockedBy', ['members'])
            ->where('moduleAvailability.schedules.enabled', true)->etc());
        $this->patchJson('/ru/gym/'.$this->gym->id.'/roles', [
            'draft_uuid' => $draft['uuid'], 'version' => $draft['version'],
            'roles' => ['trainer' => ['schedules.access'], 'admin' => [...$draft['roles']['admin']['permissions'], 'discounts.manage']],
        ])->assertUnprocessable()->assertJsonValidationErrors('roles.admin');
        $this->assertSame($before, $this->definitions());
    }

    public function test_synced_module_disabled_after_form_load_blocks_a_stale_form_and_preserves_grants(): void
    {
        $this->grant(['schedules.access']);
        $draft = $this->draft();
        $this->actingAs($this->super)->get('/en/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('moduleAvailability.schedules.enabled', true)->etc());
        // SPITAK receives owner module settings through synchronization.
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'schedules')->update(['enabled' => false]);
        $before = $this->definitions();
        $this->patchJson('/en/gym/'.$this->gym->id.'/roles', [
            'draft_uuid' => $draft['uuid'], 'version' => $draft['version'], 'roles' => ['admin' => []],
        ])->assertUnprocessable()->assertJsonValidationErrors('roles.admin');
        $this->assertSame($before, $this->definitions());

        // An enabled section can still be edited with the disabled section's grants preserved.
        $this->patchJson('/en/gym/'.$this->gym->id.'/roles', [
            'draft_uuid' => $draft['uuid'], 'version' => $draft['version'],
            'roles' => ['admin' => ['schedules.access', 'contact_notes.access']],
        ])->assertOk()->assertJsonPath('editor.moduleAvailability.schedules.enabled', false);
        $this->assertContains('schedules.access', $this->draft()['roles']['admin']['permissions']);
        $this->assertFalse(app(\App\Services\Access\SectionAccessService::class)->capabilities($this->actor)['schedules']);
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'schedules')->update(['enabled' => true]);
        $this->assertTrue(app(\App\Services\Access\SectionAccessService::class)->capabilities($this->actor)['schedules']);
        $this->get('/en/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('moduleAvailability.schedules.enabled', true)->etc());
    }

    public function test_disabled_permissions_block_every_section_and_generic_table_mutations(): void
    {
        foreach ([['GET','trainer'], ['GET','trainer/my-schedules'], ['GET','schedule'], ['GET','schedule/create'],
            ['POST','schedule'], ['GET','schedule/trainer-occupancy'], ['GET','contact-notes'], ['GET','contact-notes/lookup'],
            ['POST','contact-notes'], ['GET','discount'], ['GET','discount/create'], ['POST','discount'],
            ['GET','entry-reports'], ['GET','entry-reports/export'], ['GET','reports/entry-exit'], ['GET','reports/entry-exit/export']] as [$verb,$path]) {
            $this->json($verb, '/en/'.$path, [])->assertForbidden();
        }
        $discount = \App\Models\Discount::query()->create(['gym_id' => $this->gym->id,'type'=>'percent','value'=>10,'status'=>true]);
        $this->patchJson('/tables/discounts/'.$discount->id.'/toggle-active')->assertForbidden();
        $this->deleteJson('/tables/discounts/'.$discount->id)->assertForbidden();
        $this->assertTrue((bool) $discount->fresh()->status);
    }

    public function test_each_section_is_independent_and_disabling_its_module_revokes_the_grant(): void
    {
        foreach (\App\Services\Access\SectionAccessService::PERMISSIONS as $module => $key) {
                // The two coupled partner-report grants are covered by PartnerReportAccessTest.
                if (in_array($module, ['partner_reports', 'partner_invoice_settings'], true)) continue;
            $this->grant([$key]);
            $caps = app(\App\Services\Access\SectionAccessService::class)->capabilities($this->actor);
            $this->assertSame([$module], array_keys(array_filter($caps)));
            GymModule::query()->where('gym_id',$this->gym->id)->where('module_key',$module)->update(['enabled'=>false]);
            $this->assertFalse(app(\App\Services\Access\SectionAccessService::class)->capabilities($this->actor)[$module]);
            GymModule::query()->where('gym_id',$this->gym->id)->where('module_key',$module)->update(['enabled'=>true]);
        }
    }

    public function test_training_sections_are_available_without_staff_list_permission_and_foreign_trainers_are_denied(): void
    {
        $trainer = $this->employee('trainer');
        $foreignTrainer = User::factory()->create(['gym_id'=>$this->other->id,'active'=>true]);
        $role = DB::table('roles')->where('team_id',$this->other->id)->where('name','trainer')->value('id');
        DB::table('model_has_roles')->insert(['role_id'=>$role,'model_type'=>$foreignTrainer->getMorphClass(),'model_id'=>$foreignTrainer->id,'team_id'=>$this->other->id]);
        $this->grant(['trainers.access']);
        $this->get('/en/trainer')->assertOk()->assertInertia(fn (Assert $p)=>$p->has('users.data',1)->where('users.data.0.id',$trainer->id)->where('canViewStaffList',false)->etc());
        $this->get('/en/trainer/'.$trainer->id.'/profile')->assertOk();
        $this->postJson('/en/trainer/'.$foreignTrainer->id.'/freeze',[])->assertForbidden();
        $this->get('/en/trainer/'.$foreignTrainer->id.'/edit')->assertForbidden();
    }

    public function test_single_schedule_grant_allows_crud_only_for_exclusive_own_gym_schedules(): void
    {
        $this->grant(['schedules.access']);
        $schedule = \App\Models\ScheduleName::query()->create(['name'=>'Own','status'=>true]);
        \App\Models\GymSchedule::query()->create(['gym_id'=>$this->gym->id,'schedule_name_id'=>$schedule->id]);
        $foreign = \App\Models\ScheduleName::query()->create(['name'=>'Foreign','status'=>true]);
        \App\Models\GymSchedule::query()->create(['gym_id'=>$this->other->id,'schedule_name_id'=>$foreign->id]);
        $this->get('/en/schedule')->assertOk();
        $this->get('/en/schedule/create')->assertOk();
        $this->get('/en/schedule/edit/'.$schedule->id)->assertOk();
        $this->deleteJson('/tables/schedule-names/'.$foreign->id)->assertForbidden();
        $this->putJson('/en/schedule/'.$foreign->id,[])->assertForbidden();
        \App\Models\GymSchedule::query()->create(['gym_id'=>$this->other->id,'schedule_name_id'=>$schedule->id]);
        $this->deleteJson('/en/schedule/'.$schedule->id)->assertForbidden();
        $this->assertModelExists($schedule);
    }

    public function test_discount_management_does_not_grant_applying_discounts_or_access_to_foreign_discounts(): void
    {
        $this->grant(['discounts.manage']);
        $own=\App\Models\Discount::query()->create(['gym_id'=>$this->gym->id,'type'=>'percent','value'=>10,'status'=>true]);
        $foreign=\App\Models\Discount::query()->create(['gym_id'=>$this->other->id,'type'=>'percent','value'=>20,'status'=>true]);
        $this->get('/en/discount')->assertOk();
        $this->get('/en/discount/create')->assertOk();
        $this->patchJson('/tables/discounts/'.$own->id.'/toggle-active', ['column'=>'status'])->assertOk();
        $this->deleteJson('/tables/discounts/'.$foreign->id)->assertForbidden();
        $this->patchJson('/en/discount/'.$foreign->id,[])->assertForbidden();
        $this->assertFalse(app(\App\Services\MembershipSales\MembershipAccessService::class)->capabilities($this->actor)['discount']);
    }

    public function test_notes_section_cannot_be_bypassed_through_customer_profile_or_legacy_grant(): void
    {
        $this->person->update(['phone'=>'+37499123456']);
        $this->grant(['members.profile.view','members.notes.create']);
        $this->get('/en/person/profile/'.$this->person->id)->assertOk()->assertInertia(fn (Assert $p)=>$p
            ->has('contactNotes.data',0)->where('canAddContactNote',false)->etc());
        $this->postJson('/en/person/profile/'.$this->person->id.'/notes',['note'=>'Hidden'])->assertForbidden();
        $this->grant(['contact_notes.access']);
        $this->get('/en/contact-notes')->assertOk();
        $this->getJson('/en/contact-notes/lookup?phone=123456')->assertUnprocessable();
        $this->getJson('/en/contact-notes/lookup?phone=077123456')->assertOk();
        $this->postJson('/en/person/profile/'.$this->foreign->id.'/notes',['note'=>'Foreign'])->assertForbidden();
    }

    public function test_entry_reports_view_and_export_use_the_same_single_permission(): void
    {
        $this->grant(['reports.entry.access']);
        $this->get('/en/entry-reports')->assertOk();
        $this->get('/en/entry-reports/export')->assertOk();
        $this->get('/en/reports/entry-exit')->assertOk();
        $this->get('/en/reports/entry-exit/export')->assertOk();
        $this->get('/en/discount')->assertForbidden();
    }
    public function test_trainer_role_keeps_its_own_records_and_cannot_use_payroll_mutations(): void
    {
        $trainer=$this->employee('trainer'); $other=$this->employee('trainer');
        $draft=$this->draft();
        app(GymRoleDraftService::class)->updatePermissions($this->super,$this->gym->id,$draft['version'],[
            'trainer'=>['trainers.access','schedules.access','trainer_occupancy.access'],
        ],$draft['uuid']);
        $this->actingAs($trainer)->get('/en/trainer')->assertOk()->assertInertia(fn (Assert $p)=>$p
            ->has('users.data',1)->where('users.data.0.id',$trainer->id)->where('trainerOnly',true)->etc());
        $this->get('/en/trainer/'.$trainer->id.'/profile')->assertOk()->assertInertia(fn (Assert $p)=>$p
            ->missing('trainer.trainer_commissions')->missing('trainer.trainer_monthly_salaries')->etc());
        $this->get('/en/trainer/'.$other->id.'/profile')->assertForbidden();
        $this->patchJson('/en/trainer/'.$trainer->id.'/salary/status',[])->assertForbidden();
        $this->patchJson('/en/trainer/'.$trainer->id.'/salary/transfer',[])->assertForbidden();
        $this->postJson('/en/schedule',[])->assertForbidden();
        $this->get('/en/schedule/create')->assertForbidden();
        $this->get('/en/schedule/trainer-occupancy?trainer_id='.$other->id)->assertOk()->assertInertia(fn (Assert $p)=>$p
            ->where('selectedTrainerId',$trainer->id)->etc());
    }

    public function test_reports_never_switch_an_employee_to_another_gym_via_filters(): void
    {
        $this->grant(['reports.entry.access']);
        $rows=[];
        foreach ([[$this->person,$this->gym],[$this->foreign,$this->other]] as [$person,$gym]) {
            $rows[]=\App\Models\AttendanceSheet::query()->create(['relation_type'=>Person::class,'relation_id'=>$person->id,
                'gym_id'=>$gym->id,'entry_code'=>'TEST','date'=>now(),'direction'=>'entry','type'=>'manual']);
        }
        $this->get('/en/entry-reports?client_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p)=>$p
            ->has('reports.data',1)->where('reports.data.0.id',$rows[0]->id)->where('canSelectClient',false)->etc());
        $this->getJson('/en/entry-reports/'.$rows[1]->id)->assertForbidden();
        $this->get('/en/reports/entry-exit?client_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p)=>$p
            ->has('visits.data',1)->where('visits.data.0.id',$rows[0]->id)->etc());
        $exports=app(\App\Services\EntryReports\EntryReportService::class)->exportRows(['client_id'=>$this->other->id]);
        $this->assertSame([$rows[0]->id],$exports->pluck('id')->all());
    }

    public function test_revocation_is_immediate_and_a_failed_multi_section_save_does_not_partially_publish(): void
    {
        $this->grant(['schedules.access','discounts.manage']);
        $this->get('/en/schedule')->assertOk();
        $before=$this->definitions();
        DB::unprepared("CREATE TRIGGER reject_sections BEFORE INSERT ON activity_logs WHEN NEW.action = 'gym.roles_published' BEGIN SELECT RAISE(ABORT, 'sections failure'); END");
        try {
            $this->grant(['trainers.access','contact_notes.access']);
            $this->fail('Expected publication rollback');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertSame($before,$this->definitions());
        }
        DB::unprepared('DROP TRIGGER reject_sections');
        $this->grant([]);
        $this->get('/en/schedule')->assertForbidden();
        $this->get('/en/discount')->assertForbidden();
    }

    public function test_trainer_pagination_does_not_reload_hidden_salary_relations(): void
    {
        $this->grant(['trainers.access']);
        $trainer = $this->employee('trainer');
        $trainer->setRelation('trainedPersonMemberships', collect());
        $trainer->preventsLazyLoading = true;
        $this->partialMock(\App\Services\Trainer\TrainerService::class, fn ($mock) => $mock->shouldReceive('profileData')->once()->with($trainer->id)->andReturn(['trainer' => $trainer]));
        $this->get('/en/trainer/'.$trainer->id.'/profile?per_page=all')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('commissions.data', 0)->has('monthlySalaries.data', 0)
            ->where('profileTotals.commissions', 0)->where('profileTotals.salaries', 0)->etc());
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
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'], ['admin' => $permissions], $draft['uuid']);
    }

    private function draft(): array
    {
        return app(\App\Support\Access\GymRoleDraftSnapshot::class)->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole());
    }

    private function definitions(): string
    {
        return json_encode([DB::table('gym_role_drafts')->get(), DB::table('gym_role_publications')->get(), DB::table('role_has_permissions')->get()], JSON_THROW_ON_ERROR);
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
