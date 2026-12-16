<?php

namespace Tests\Feature;

use App\Http\Requests\People\StorePersonVisitRequest;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class ManualVisitFutureDateTest extends TestCase
{
    public function test_manual_entry_accepts_the_current_minute_but_rejects_future_minutes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 14:30:20', 'Asia/Yerevan'));

        try {
            $rules = (new StorePersonVisitRequest)->rules();
            $validate = fn (string $dateTime) => Validator::make([
                'action' => 'entry',
                'manual_datetime' => $dateTime,
            ], $rules);

            $this->assertTrue($validate('2026-12-15T14:30')->passes());
            $this->assertTrue($validate('2026-12-14T14:30')->passes());
            $this->assertTrue($validate('2026-12-15T14:31')->fails());
            $this->assertTrue($validate('2026-12-16T09:00')->fails());
        } finally {
            Carbon::setTestNow();
        }
    }
}
