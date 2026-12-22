<?php

namespace App\Http\Controllers\VisitorServices;

use App\Http\Controllers\Controller;
use App\Models\VisitorServiceUse;
use App\Services\Notifications\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VisitorServiceExpiryController extends Controller
{
    public function pending(Request $request, NotificationService $notifications): JsonResponse
    {
        $user = $request->user();
        $gymId = app(\App\Services\Access\VisitorServiceAccessService::class)->gymId($user);

        $uses = VisitorServiceUse::query()
            ->with('sale.person')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->whereNull('expiry_modal_acknowledged_at')
            ->where('expiry_alerts_enabled', true)
            ->whereHas('sale', fn ($query) => $query
                ->where('sold_by', $user->id)
                ->where('gym_id', $gymId))
            ->orderBy('expires_at')->orderBy('id')->limit(20)->get();

        return response()->json(['unread_count' => $notifications->unreadCount($user), 'sessions' => $uses
            ->filter(fn (VisitorServiceUse $use) => $use->sale?->person !== null)
            ->map(fn (VisitorServiceUse $use) => [
                'seller_id' => $user->id,
                'service_use_id' => $use->id,
                'person_name' => trim($use->sale->person->name.' '.$use->sale->person->surname),
                'service_name' => $use->sale->name,
                'expires_at' => $use->expires_at->copy()->timezone('Asia/Yerevan')->toDateTimeString(),
            ])->values()]);
    }

    public function acknowledge(Request $request, string $locale, $use): JsonResponse
    {
        $user = $request->user();
        $gymId = app(\App\Services\Access\VisitorServiceAccessService::class)->gymId($user);
        $session = VisitorServiceUse::query()->with('sale')->findOrFail((int) $use);
        abort_unless($user?->gym_id
            && (int) $session->sale?->sold_by === (int) $user->id
            && (int) $session->sale->gym_id === $gymId
            && $session->expires_at?->lte(now()), 404);

        if ($session->expiry_modal_acknowledged_at === null) {
            $session->update(['expiry_modal_acknowledged_at' => now()]);
        }

        return response()->json(['acknowledged' => true]);
    }
}
