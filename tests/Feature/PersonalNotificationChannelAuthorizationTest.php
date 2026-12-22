<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\User;
use App\Services\OwnerSales\OwnerSaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PersonalNotificationChannelAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->withoutVite();
        $this->mock(OwnerSaleService::class, fn ($mock) => $mock->shouldReceive('gymHasAccess')->andReturnTrue());
        config()->set('broadcasting.default', 'pusher');
        config()->set('broadcasting.connections.pusher', [
            'driver' => 'pusher', 'key' => 'test-key', 'secret' => 'test-secret',
            'app_id' => 'test-app', 'options' => ['cluster' => 'mt1'],
        ]);
        Broadcast::purge();
        require base_path('routes/channels.php');
    }

    public function test_employee_can_subscribe_only_to_their_own_notifications_without_role_permissions(): void
    {
        $user = User::factory()->create(['active' => true, 'gym_id' => null]);
        $other = User::factory()->create(['active' => true]);
        $this->actingAs($user)->postJson('/broadcasting/auth', $this->channel($user->id))
            ->assertOk()->assertJsonStructure(['auth']);
        $this->postJson('/broadcasting/auth', $this->channel($other->id))->assertForbidden();
    }

    public function test_person_with_the_same_numeric_id_cannot_authorize_employee_notifications(): void
    {
        $user = User::factory()->create(['active' => true]);
        $person = Person::query()->create(['id' => $user->id, 'name' => 'Mobile client', 'phone' => null]);
        $authorize = Broadcast::getChannels()['App.Models.User.{id}'];
        $this->assertFalse($authorize($person, (string) $user->id));
    }

    public function test_stale_session_cannot_authorize_notifications_of_an_inactive_or_deleted_employee(): void
    {
        $user = User::factory()->create(['active' => true]);
        $authorize = Broadcast::getChannels()['App.Models.User.{id}'];
        DB::table('users')->where('id', $user->id)->update(['active' => false]);
        $this->assertFalse($authorize($user, (string) $user->id));
        DB::table('users')->where('id', $user->id)->update(['active' => true, 'deleted_at' => now()]);
        $this->assertFalse($authorize($user, (string) $user->id));
    }

    private function channel(int $id): array
    {
        return ['socket_id' => '123.456', 'channel_name' => 'private-App.Models.User.'.$id];
    }
}
