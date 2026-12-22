<?php

namespace Tests\Feature;

use App\Models\ContactNote;
use App\Models\ContactProfile;
use App\Models\Gym;
use App\Models\MembershipCategory;
use App\Models\MembershipPlan;
use App\Models\PaymentMethod;
use App\Models\Person;
use App\Models\Role;
use App\Models\SalespersonCommission;
use App\Models\User;
use App\Services\MembershipSales\ContactNoteOwnershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DeletedContactOwnerSaleTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['sales_manager', 'manager'])]
    #[TestWith(['manager', 'sales_manager'])]
    public function test_sale_transfers_a_deleted_employees_contact_group_to_the_selected_recipient(
        string $formerRole,
        string $newRole,
    ): void {
        Bus::fake();
        $gym = Gym::query()->create(['name' => 'Central']);
        $otherGym = Gym::query()->create(['name' => 'North']);
        $former = $this->employee($gym, $formerRole);
        $seller = $this->employee($gym, $newRole);
        $replacement = $this->employee($gym, $newRole);
        $outsider = $this->employee($otherGym, 'sales_manager');
        $ownership = app(ContactNoteOwnershipService::class);
        $first = $ownership->create($former, '099 123-456', 'Original note', ['name' => 'Primary']);
        $unrelated = $ownership->create($former, '099 123-459', 'Unrelated contact');
        $outside = $ownership->create($outsider, '099 123-457', 'Contact in another gym');

        $locale = ['locale' => 'en'];
        $this->actingAs($former)->post(route('contact-notes.add-related', [
            ...$locale, 'contactProfile' => $first->contact_profile_id,
        ]), [
            'phone_number' => '099 123-457', 'name' => 'Related', 'note' => 'Related phone note',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $related = ContactNote::query()->where('note', 'Related phone note')->sole();
        $legacy = ContactNote::query()->create([
            'user_id' => $former->id, 'writer_id' => $former->id,
            'phone_number' => '99123457', 'note' => 'Legacy note without a profile',
        ]);

        $admin = $this->employee($gym, 'admin');
        $this->actingAs($admin)->deleteJson('/tables/users/'.$former->id)->assertOk();
        $this->assertSoftDeleted($former);
        $this->actingAs($seller)->get(route('contact-notes.index', [
            ...$locale, 'sales_manager_id' => $former->id, 'phone_number' => '099 123-457',
        ]))->assertInertia(fn (Assert $page) => $page
            ->where('contacts.total', 1)
            ->where('contacts.data.0.user.id', $former->id)
            ->has('contacts.data.0.members', 2));

        $person = Person::query()->create([
            'name' => 'Customer', 'email' => 'contact-replacement@example.com',
            'phone' => '+37499123457', 'password' => 'password',
        ]);
        $person->gyms()->attach($gym->id);
        $category = MembershipCategory::query()->create(['gym_id' => $gym->id, 'slug' => 'monthly']);
        $plan = MembershipPlan::query()->create([
            'membership_category_id' => $category->id,
            'gym_id' => $gym->id,
            'price' => 100,
            'price_value' => 10,
            'duration_type' => 'month',
            'duration_value' => 1,
            'active' => true,
            'allowed_seller_uuids' => [$seller->uuid],
        ]);
        $payment = PaymentMethod::query()->create(['slug' => 'cash']);
        $saleRoutes = [...$locale, 'person' => $person->id];
        $create = route('membership_sale.create', $saleRoutes);
        $store = route('membership_sale.store', $saleRoutes);

        $this->get($create)->assertInertia(fn (Assert $page) => $page
            ->where('contactNoteManagerIdsByGym.'.$gym->id, null)
            ->where('contactTransferGymIds', [$gym->id])
            ->has('salesManagers', 2));

        $sale = [
            'membership_plan_id' => $plan->id,
            'start_date' => now()->toDateString(),
            'is_hdm' => true,
            'hdm_processed_externally' => true,
            'is_full_payment' => true,
            'amount' => 100,
            'payment_method_id' => $payment->id,
        ];
        $this->postJson($store, [...$sale, 'sales_manager_id' => $outsider->id])
            ->assertUnprocessable()->assertJsonValidationErrors('sales_manager_id');
        $this->assertDatabaseCount('membership_sales', 0);
        $this->assertSame($former->id, $first->fresh()->user_id);

        $this->postJson($store, [...$sale, 'sales_manager_id' => $replacement->id])->assertCreated();
        foreach ([$first, $related, $legacy] as $note) {
            $updated = $note->fresh();
            $this->assertSame($replacement->id, $updated->user_id);
            $this->assertSame($former->id, $updated->writer_id);
            $this->assertSame($note->note, $updated->note);
            $this->assertGreaterThan($note->version, $updated->version);
        }
        $this->assertSame($related->contact_profile_id, $legacy->fresh()->contact_profile_id);
        $this->assertSame(
            [$replacement->id, $replacement->id],
            ContactProfile::query()->where('gym_id', $gym->id)
                ->where('group_uuid', $first->profile->group_uuid)->orderBy('id')->pluck('user_id')->all(),
        );
        $this->assertSame('Related', $related->profile->fresh()->name);
        $this->assertSame($former->id, $unrelated->fresh()->user_id);
        $this->assertSame($outsider->id, $outside->fresh()->user_id);
        $this->assertSame($replacement->id, SalespersonCommission::query()->sole()->salesperson_id);
        $this->get($create)->assertInertia(fn (Assert $page) => $page
            ->where('contactNoteManagerIdsByGym.'.$gym->id, $replacement->id)
            ->where('contactTransferGymIds', []));
    }

    private function employee(Gym $gym, string $role): User
    {
        $user = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $user->assignRole(Role::query()->firstOrCreate([
            'name' => $role, 'guard_name' => 'web', 'g_name' => $role,
        ]));

        return $user;
    }
}
