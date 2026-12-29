<?php

namespace App\Http\Middleware;

use App\Models\MembershipCategory;
use App\Models\MembershipPlan;
use App\Models\MembershipSale;
use App\Models\Person;
use App\Models\PersonMembership;
use App\Services\Access\GymPermissionContext;
use App\Services\MembershipSales\MembershipAccessService;
use App\Services\People\MemberAccessService;
use Closure;
use Illuminate\Http\Request;

/** Runs before FormRequest validation, and before any financial/HDM side effect. */
class AuthorizeMembershipAccess
{
    private function checkPlanReferences(Request $request, ?MembershipPlan $plan): void
    {
        $gymId = $plan?->gym_id ?? $request->user()->gym_id;
        if ($gymId === null) return;
        $categoryId = $request->input('membership_category_id');
        if (is_numeric($categoryId)) {
            abort_unless(MembershipCategory::query()->whereKey($categoryId)->where('gym_id', $gymId)->exists(), 403);
        }
        $scheduleId = $request->input('schedule_name_id');
        if (is_numeric($scheduleId)) {
            abort_unless(\App\Models\ScheduleName::query()->whereKey($scheduleId)
                ->whereHas('gymSchedules', fn ($q) => $q->where('gym_id', $gymId))->exists(), 403);
        }
        $trainers = $request->input('trainers', []);
        if (! is_array($trainers)) return; // FormRequest reports malformed values.
        foreach ($trainers as $trainer) {
            if (! is_array($trainer) || ! is_numeric($trainer['trainer_id'] ?? null)) continue;
            abort_unless(\App\Models\User::query()->whereKey($trainer['trainer_id'])
                ->where('gym_id', $gymId)->withTrainerRole()->exists(), 403);
        }
    }

    public function handle(Request $request, Closure $next): mixed
    {
        if (! config('permission.teams')) return $next($request);
        $access = app(MembershipAccessService::class);
        $name = $request->route()->getName();
        $method = $request->route()->getActionMethod();
        if (str_starts_with($name, 'membership_plan.') || str_starts_with($name, 'membership-category.')) {
            $plan = str_starts_with($name, 'membership_plan.');
            $record = $request->route('id') ? ($plan ? MembershipPlan::query() : MembershipCategory::query())->findOrFail($request->route('id')) : null;
            $access->authorize($plan ? 'plans' : 'categories', gymId: $record?->gym_id);
            if ($plan && in_array($method, ['store', 'update'], true)) $this->checkPlanReferences($request, $record);
        } elseif (str_starts_with($name, 'sale_contract.')) {
            if ($request->route('sale') !== null) {
                $sale = MembershipSale::query()->findOrFail($request->route('sale'));
                $access->authorize(in_array($method, ['show', 'download', 'downloadWhite'], true) ? 'profile' : 'update', $sale);
            }
        } elseif ($method === 'activateWaitingMembership') {
            app(MemberAccessService::class)->authorize($request->user(), 'members.visits.record');
            $ids = $request->input('membership_ids', [$request->route('id')]);
            abort_unless(is_array($ids) && $ids !== [], 422);
            foreach ($ids as $id) {
                abort_unless(is_numeric($id), 422);
                $membership = PersonMembership::query()->findOrFail($id);
                if (! app(GymPermissionContext::class)->isPlatformOwner($request->user())) {
                    abort_unless((int) $membership->gym_id === (int) $request->user()->gym_id, 403);
                }
            }
        } else {
            $action = match ($method) {
                'list' => 'view', 'create', 'store', 'storeSingleVisit' => 'sell',
                'edit', 'update', 'changeTrainer', 'updateTrainer', 'guests', 'storeGuest', 'lookupGuest', 'storeReminder' => 'update',
                'freezes', 'storeFreeze', 'cancelFreeze' => 'freeze',
                'storePayment', 'retryPaymentHdmReceipt', 'checkPaymentHdmReceipt', 'resolveCardPayment' => 'pay',
                'storeRefund' => 'refund', 'terminateWithPrepaymentRefund', 'resumePrepaymentTermination', 'cancel' => 'cancel',
                'destroy' => 'delete', 'payments' => 'profile', default => abort(403),
            };
            $sale = $request->route('id') === null ? null : MembershipSale::query()->findOrFail($request->route('id'));
            if ($method === 'payments') {
                $flags = $access->capabilities($request->user(), $sale?->gym_id);
                abort_unless($flags['profile'] || $flags['pay'] || $flags['refund'] || $flags['cancel'], 403);
            } else {
                $access->authorize($action, $sale);
            }
            if (in_array($method, ['terminateWithPrepaymentRefund', 'resumePrepaymentTermination'], true)
                || ($method === 'resolveCardPayment' && $request->input('outcome') === 'refunded_externally')) {
                $access->authorize('refund', $sale);
            }
            if (in_array($method, ['create', 'store', 'storeSingleVisit'], true)) {
                $person = Person::query()->findOrFail($request->route('person'));
                abort_unless(app(GymPermissionContext::class)->isPlatformOwner($request->user())
                    || $person->gyms()->where('gyms.id', $request->user()->gym_id)->exists(), 403);
            }
        }
        return $next($request);
    }
}
