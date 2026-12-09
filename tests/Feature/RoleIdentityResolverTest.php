<?php

namespace Tests\Feature;

use App\Services\Access\RoleIdentityResolver;
use App\Support\Access\GymRoleIdentity;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RoleIdentityResolverTest extends TestCase
{
    private const GYM = 'a29bc8af-3c2f-46d7-a917-71a31a2d097d';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('gyms', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid');
            $table->softDeletes();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->unsignedBigInteger('team_id')->nullable();
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('team_id')->nullable();
        });
        DB::table('gyms')->insert([
            ['id' => 9, 'uuid' => self::GYM],
            ['id' => 7, 'uuid' => 'b29bc8af-3c2f-46d7-a917-71a31a2d097d'],
        ]);
        DB::table('roles')->insert([
            ['id' => 41, 'name' => 'admin', 'guard_name' => 'web', 'team_id' => 9],
            ['id' => 42, 'name' => 'admin', 'guard_name' => 'web', 'team_id' => 7],
            ['id' => 43, 'name' => 'admin', 'guard_name' => 'web', 'team_id' => null],
            ['id' => 44, 'name' => 'owner', 'guard_name' => 'web', 'team_id' => null],
            ['id' => 45, 'name' => 'owner', 'guard_name' => 'web', 'team_id' => 9],
            ['id' => 46, 'name' => 'admin', 'guard_name' => 'api', 'team_id' => 9],
        ]);
    }

    public function test_scoped_resolution_maps_the_gym_uuid_to_local_ids_and_never_writes(): void
    {
        $before = $this->snapshot();
        $resolver = app(RoleIdentityResolver::class);
        $this->assertSame(41, $resolver->scopedRoleId(DB::connection(), GymRoleIdentity::gym(self::GYM, 'admin')));
        $this->assertSame(42, $resolver->scopedRoleId(DB::connection(), GymRoleIdentity::gym('b29bc8af-3c2f-46d7-a917-71a31a2d097d', 'admin')));
        $this->assertSame(44, $resolver->scopedRoleId(DB::connection(), GymRoleIdentity::platformOwner()));
        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(config('permission.teams'));
    }

    public function test_same_portable_identity_resolves_after_numeric_ids_change(): void
    {
        $identity = GymRoleIdentity::gym(self::GYM, 'admin');
        DB::table('gyms')->where('id', 9)->update(['id' => 91]);
        DB::table('roles')->where('id', 41)->update(['id' => 141, 'team_id' => 91]);
        $this->assertSame(141, app(RoleIdentityResolver::class)->scopedRoleId(DB::connection(), $identity));
    }

    public function test_scoped_assignments_transfer_by_gym_uuid_across_two_distinct_databases(): void
    {
        DB::table('model_has_roles')->insert(['role_id' => 41, 'model_type' => User::class, 'model_id' => 5, 'team_id' => 9]);
        config()->set('database.connections.role_identity_target', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        DB::purge('role_identity_target');
        try {
            $target = DB::connection('role_identity_target');
            $target->getSchemaBuilder()->create('gyms', function (Blueprint $table): void {
                $table->id(); $table->uuid('uuid'); $table->softDeletes();
            });
            $target->getSchemaBuilder()->create('roles', function (Blueprint $table): void {
                $table->id(); $table->string('name'); $table->string('guard_name'); $table->unsignedBigInteger('team_id')->nullable();
            });
            $target->table('gyms')->insert(['id' => 91, 'uuid' => self::GYM]);
            $target->table('roles')->insert([
                ['id' => 141, 'name' => 'admin', 'guard_name' => 'web', 'team_id' => 91],
                ['id' => 41, 'name' => 'admin', 'guard_name' => 'web', 'team_id' => 9],
            ]);
            $before = $this->snapshot();
            $resolver = app(RoleIdentityResolver::class);
            $identities = $resolver->scopedAssignments(DB::connection(), 5, User::class, self::GYM);
            $this->assertCount(1, $identities);
            $this->assertSame(GymRoleIdentity::gym(self::GYM, 'admin')->key(), $identities[0]->key());
            $this->assertSame(141, $resolver->scopedRoleId($target, $identities[0]));
            $this->assertSame($before, $this->snapshot());
            $this->assertSame(2, $target->table('roles')->count());
        } finally {
            DB::purge('role_identity_target');
        }
    }

    public function test_assignment_to_other_gym_cannot_be_relabelled_as_selected_gym(): void
    {
        DB::table('model_has_roles')->insert(['role_id' => 42, 'model_type' => User::class, 'model_id' => 5, 'team_id' => 7]);
        $this->expectException(RuntimeException::class);
        app(RoleIdentityResolver::class)->scopedAssignments(DB::connection(), 5, User::class, self::GYM);
    }

    public function test_role_and_pivot_scope_must_agree(): void
    {
        DB::table('model_has_roles')->insert(['role_id' => 41, 'model_type' => User::class, 'model_id' => 5, 'team_id' => 7]);
        $this->expectException(RuntimeException::class);
        app(RoleIdentityResolver::class)->scopedAssignments(DB::connection(), 5, User::class, self::GYM);
    }

    public function test_unscoped_assignment_is_not_inferred_from_the_users_gym(): void
    {
        DB::table('model_has_roles')->insert(['role_id' => 41, 'model_type' => User::class, 'model_id' => 5]);
        $this->expectException(RuntimeException::class);
        app(RoleIdentityResolver::class)->scopedAssignments(DB::connection(), 5, User::class, self::GYM);
    }

    public function test_global_same_name_role_cannot_be_attached_as_a_gym_role(): void
    {
        DB::table('model_has_roles')->insert(['role_id' => 43, 'model_type' => User::class, 'model_id' => 5, 'team_id' => 9]);
        $this->expectException(RuntimeException::class);
        app(RoleIdentityResolver::class)->scopedAssignments(DB::connection(), 5, User::class, self::GYM);
    }

    public function test_global_owner_cannot_have_a_gym_scoped_pivot(): void
    {
        DB::table('model_has_roles')->insert(['role_id' => 44, 'model_type' => User::class, 'model_id' => 5, 'team_id' => 9]);
        $this->expectException(RuntimeException::class);
        app(RoleIdentityResolver::class)->scopedAssignments(DB::connection(), 5, User::class, self::GYM);
    }

    public function test_duplicate_scoped_pivots_are_not_silently_combined(): void
    {
        $pivot = ['role_id' => 41, 'model_type' => User::class, 'model_id' => 5, 'team_id' => 9];
        DB::table('model_has_roles')->insert([$pivot, $pivot]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Duplicate scoped role assignment');
        app(RoleIdentityResolver::class)->scopedAssignments(DB::connection(), 5, User::class, self::GYM);
    }

    public function test_other_models_and_unassigned_users_do_not_gain_inferred_roles(): void
    {
        DB::table('model_has_roles')->insert(['role_id' => 41, 'model_type' => 'ExternalModel', 'model_id' => 5, 'team_id' => 9]);
        $this->assertSame([], app(RoleIdentityResolver::class)->scopedAssignments(DB::connection(), 5, User::class, self::GYM));
    }

    public function test_founder_is_a_gym_assignment_separate_from_platform_owner(): void
    {
        DB::table('roles')->insert(['id' => 47, 'name' => 'founder', 'guard_name' => 'web', 'team_id' => 9]);
        DB::table('model_has_roles')->insert([
            ['role_id' => 47, 'model_type' => User::class, 'model_id' => 5, 'team_id' => 9],
            ['role_id' => 44, 'model_type' => User::class, 'model_id' => 6, 'team_id' => null],
        ]);
        $resolver = app(RoleIdentityResolver::class);
        $this->assertSame(GymRoleIdentity::gym(self::GYM, 'founder')->key(), $resolver->scopedAssignments(DB::connection(), 5, User::class, self::GYM)[0]->key());
        $this->assertSame(GymRoleIdentity::platformOwner()->key(), $resolver->scopedAssignments(DB::connection(), 6, User::class, null)[0]->key());
    }

    public function test_scoped_owner_is_rejected_instead_of_becoming_a_platform_account(): void
    {
        DB::table('model_has_roles')->insert(['role_id' => 45, 'model_type' => User::class, 'model_id' => 5, 'team_id' => 9]);
        $this->expectException(RuntimeException::class);
        app(RoleIdentityResolver::class)->scopedAssignments(DB::connection(), 5, User::class, self::GYM);
    }

    public function test_owner_with_additional_gym_roles_requires_an_explicit_migration_decision(): void
    {
        DB::table('model_has_roles')->insert([
            ['role_id' => 44, 'model_type' => User::class, 'model_id' => 5, 'team_id' => null],
            ['role_id' => 41, 'model_type' => User::class, 'model_id' => 5, 'team_id' => 9],
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('reviewed separately');
        app(RoleIdentityResolver::class)->scopedAssignments(DB::connection(), 5, User::class, self::GYM);
    }

    public function test_scoped_assignment_reader_does_not_drop_orphans(): void
    {
        DB::table('model_has_roles')->insert(['role_id' => 999, 'model_type' => User::class, 'model_id' => 5, 'team_id' => 9]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('missing role');
        app(RoleIdentityResolver::class)->scopedAssignments(DB::connection(), 5, User::class, self::GYM);
    }

    public function test_missing_scoped_role_does_not_fall_back_to_global_or_other_gym(): void
    {
        DB::table('roles')->where('id', 41)->delete();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exactly one local role');
        app(RoleIdentityResolver::class)->scopedRoleId(DB::connection(), GymRoleIdentity::gym(self::GYM, 'admin'));
    }

    public function test_owner_does_not_fall_back_to_a_gym_scoped_owner(): void
    {
        DB::table('roles')->where('id', 44)->delete();
        $this->expectException(RuntimeException::class);
        app(RoleIdentityResolver::class)->scopedRoleId(DB::connection(), GymRoleIdentity::platformOwner());
    }

    public function test_duplicate_scoped_roles_are_rejected(): void
    {
        DB::table('roles')->insert(['name' => 'admin', 'guard_name' => 'web', 'team_id' => 9]);
        $this->expectException(RuntimeException::class);
        app(RoleIdentityResolver::class)->scopedRoleId(DB::connection(), GymRoleIdentity::gym(self::GYM, 'admin'));
    }

    public function test_deleted_gym_is_rejected_even_when_its_role_exists(): void
    {
        DB::table('gyms')->where('id', 9)->update(['deleted_at' => now()]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unique active local gym');
        app(RoleIdentityResolver::class)->scopedRoleId(DB::connection(), GymRoleIdentity::gym(self::GYM, 'admin'));
    }

    public function test_missing_gym_is_rejected_instead_of_using_the_same_local_id(): void
    {
        $this->expectException(RuntimeException::class);
        app(RoleIdentityResolver::class)->scopedRoleId(DB::connection(), GymRoleIdentity::gym('c29bc8af-3c2f-46d7-a917-71a31a2d097d', 'admin'));
    }

    public function test_ambiguous_gym_uuid_is_rejected(): void
    {
        DB::table('gyms')->insert(['uuid' => self::GYM]);
        $this->expectException(RuntimeException::class);
        app(RoleIdentityResolver::class)->scopedRoleId(DB::connection(), GymRoleIdentity::gym(self::GYM, 'admin'));
    }

    public function test_scope_schema_is_required_for_scoped_lookup(): void
    {
        Schema::table('roles', fn (Blueprint $table) => $table->dropColumn('team_id'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('prepared scope column');
        app(RoleIdentityResolver::class)->scopedRoleId(DB::connection(), GymRoleIdentity::platformOwner());
    }

    public function test_legacy_mapping_preserves_guard_and_requires_exactly_one_match(): void
    {
        DB::table('roles')->delete();
        DB::table('roles')->insert([
            ['id' => 51, 'name' => 'admin', 'guard_name' => 'web'],
            ['id' => 52, 'name' => 'admin', 'guard_name' => 'api'],
        ]);
        $resolver = app(RoleIdentityResolver::class);
        $this->assertSame([52, 51], $resolver->legacyRoleIds(DB::connection(), [
            ['name' => 'admin', 'guard_name' => 'api'], ['name' => 'admin', 'guard_name' => 'web'],
        ]));
        DB::table('roles')->insert(['name' => 'admin', 'guard_name' => 'web']);
        $this->expectException(RuntimeException::class);
        $resolver->legacyRoleIds(DB::connection(), [['name' => 'admin', 'guard_name' => 'web']]);
    }

    public function test_legacy_mapping_rejects_a_repeated_identity(): void
    {
        DB::table('roles')->delete();
        DB::table('roles')->insert(['id' => 51, 'name' => 'admin', 'guard_name' => 'web']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('duplicate role identities');
        app(RoleIdentityResolver::class)->legacyRoleIds(DB::connection(), [
            ['name' => 'admin', 'guard_name' => 'web'], ['name' => 'admin', 'guard_name' => 'web'],
        ]);
    }

    #[DataProvider('identityModes')]
    public function test_case_insensitive_database_comparisons_cannot_change_role_identity(bool $scoped): void
    {
        Schema::drop('roles');
        DB::statement('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT COLLATE NOCASE, guard_name TEXT COLLATE NOCASE, team_id INTEGER NULL)');
        DB::table('roles')->insert(['id' => 41, 'name' => 'admin', 'guard_name' => 'web', 'team_id' => $scoped ? 9 : null]);
        $resolver = app(RoleIdentityResolver::class);
        $this->expectException(RuntimeException::class);
        if ($scoped) {
            $resolver->scopedRoleId(DB::connection(), GymRoleIdentity::gym(self::GYM, 'Admin'));
        } else {
            $resolver->legacyRoleIds(DB::connection(), [['name' => 'Admin', 'guard_name' => 'web']]);
        }
    }

    public static function identityModes(): array
    {
        return ['scoped' => [true], 'legacy' => [false]];
    }

    private function snapshot(): string
    {
        return json_encode([DB::table('gyms')->orderBy('id')->get(), DB::table('roles')->orderBy('id')->get(),
            DB::table('model_has_roles')->get()], JSON_THROW_ON_ERROR);
    }
}
