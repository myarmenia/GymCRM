<?php

namespace Tests\Feature;

use App\Http\Requests\Partners\StorePartnerRequest;
use App\Http\Requests\Partners\UpdatePartnerRequest;
use App\Models\Partner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class PartnerOptionalDetailsTest extends TestCase
{
    public function test_optional_details_can_be_omitted_and_cleared_without_changing_existing_details(): void
    {
        Schema::create('gyms', fn (Blueprint $table) => $table->id());
        $gymId = DB::table('gyms')->insertGetId([]);
        (require database_path('migrations/2026_05_20_110719_create_partners_table.php'))->up();

        $required = [
            'gym_id' => $gymId,
            'name' => 'Test partner',
            'address' => 'Test address',
            'phone' => '+37400000000',
            'contact_full_name' => 'Test contact',
        ];
        $details = ['email' => 'partner@example.test', 'account_number' => 'ACC-1', 'contract_number' => 'CONTRACT-1'];
        $existing = Partner::create($required + $details);

        (require database_path('migrations/2026_12_03_000000_make_partner_details_optional.php'))->up();

        $this->assertSame($details, $existing->fresh()->only(array_keys($details)));
        $validated = Validator::make($required, (new StorePartnerRequest())->rules())->validate();
        $created = Partner::create($validated + ['gym_id' => $gymId]);
        $emptyDetails = array_fill_keys(array_keys($details), null);
        $this->assertSame($emptyDetails, $created->fresh()->only(array_keys($details)));

        $validated = Validator::make($emptyDetails, (new UpdatePartnerRequest())->rules())->validate();
        $existing->update($validated);
        $this->assertSame($emptyDetails, $existing->fresh()->only(array_keys($details)));
    }

    public function test_nonempty_email_must_still_be_valid(): void
    {
        $validator = Validator::make(['email' => 'invalid-email'], (new UpdatePartnerRequest())->rules());

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('email', $validator->errors()->toArray());
    }
}

