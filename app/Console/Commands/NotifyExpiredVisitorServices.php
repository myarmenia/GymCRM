<?php

namespace App\Console\Commands;

use App\Events\VisitorServiceSessionExpired;
use App\Models\User;
use App\Models\VisitorServiceUse;
use App\Services\Notifications\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class NotifyExpiredVisitorServices extends Command
{
    protected $signature = 'visitor-services:notify-expired';
    protected $description = 'Notify staff when a sold visitor service session ends';

    public function handle(NotificationService $notifications): int
    {
        $recipientsByGym = [];
        VisitorServiceUse::query()
            ->with('sale.person')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->whereNull('notification_sent_at')
            ->where('expiry_alerts_enabled', true)
            ->orderBy('id')
            ->chunkById(100, function ($uses) use ($notifications, &$recipientsByGym) {
                foreach ($uses as $use) {
                    $sale = $use->sale;
                    if (! $sale || ! $sale->person) {
                        continue;
                    }
                    if (config('permission.teams')) {
                        $recipients = $recipientsByGym[$sale->gym_id] ??= User::query()
                            ->where('gym_id', $sale->gym_id)->where('active', true)->get()
                            ->filter(fn (User $user) => app(\App\Services\Access\VisitorServiceAccessService::class)->capabilities($user)['view'])
                            ->pluck('id');
                    } else {
                        $recipients = User::query()->role(['sales_manager', 'manager'])
                            ->where('gym_id', $sale->gym_id)->pluck('id');
                    }
                    if ($recipients->isEmpty()) {
                        continue;
                    }
                    $seller = User::query()->find($sale->sold_by);
                    $sender = $seller
                        ?? User::query()->find($recipients->first());
                    if (! $sender) {
                        continue;
                    }
                    $notifications->createForRecipientIds($sender, [
                        'about_id' => $sale->person_id,
                        'title' => __('visitor_services.notification_title'),
                        'description' => __('visitor_services.notification_description', [
                            'person' => trim($sale->person->name.' '.$sale->person->surname),
                            'service' => $sale->name,
                            'time' => $use->expires_at->copy()->timezone('Asia/Yerevan')->format('d.m.Y H:i'),
                        ]),
                    ], $recipients);
                    $use->update(['notification_sent_at' => now()]);
                    if ($seller
                        && (int) $seller->gym_id === (int) $sale->gym_id
                        && $recipients->contains($seller->id)) {
                        try {
                            broadcast(new VisitorServiceSessionExpired(
                                $seller->id,
                                $use->id,
                                trim($sale->person->name.' '.$sale->person->surname),
                                $sale->name,
                                $use->expires_at->copy()->timezone('Asia/Yerevan')->toDateTimeString(),
                            ));
                        } catch (Throwable $exception) {
                            Log::warning('visitor_service_expiry_modal_broadcast_failed', [
                                'service_use_id' => $use->id,
                                'seller_id' => $seller->id,
                                'exception' => $exception->getMessage(),
                            ]);
                        }
                    }
                }
            });

        return self::SUCCESS;
    }
}
