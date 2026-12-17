<?php

namespace App\Http\Middleware;

use App\Models\Discount;
use App\Services\Access\SectionAccessService;
use Closure;
use Illuminate\Http\Request;

class AuthorizeSectionAccess
{
    public function handle(Request $request, Closure $next, string $section): mixed
    {
        if (! config('permission.teams')) {
            if ($section === 'partner_reports') abort_unless($request->user()?->hasAnyRole(['owner', 'admin', 'founder', 'super_admin']), 403);
            return $next($request);
        }
        if ($section === 'purchases') {
            $access = app(\App\Services\Access\PurchaseAccessService::class);
            $access->gymId($request->user(), $access->action($request->route()->getActionMethod()));
            return $next($request);
        }
        if ($section === 'salaries' || ($section === 'trainers' && $request->routeIs('trainer.my-salaries', 'trainer.salary', 'trainer.salary.status', 'trainer.salary.transfer'))) {
            $salary = app(\App\Services\Access\SalaryAccessService::class);
            $action = match ($request->route()->getActionMethod()) {
                'store' => 'pay', 'void', 'updateSalaryStatus' => 'void', 'refund' => 'refund',
                'transfer', 'transferSalary' => 'transfer', default => 'read',
            };
            $salary->authorize($request->user(), $action);
            if ($request->route('id') !== null) $salary->trainer((int) $request->route('id'), $action);
            return $next($request);
        }
        if (in_array($section, ['finance', 'own_cashbox'], true)) {
            $action = $section === 'own_cashbox' ? 'ownCashbox' : match ($request->route()->getActionMethod()) {
                'store' => 'create', 'storeCategory' => 'categories', 'reverse' => 'reverse', default => 'view',
            };
            app(\App\Services\Access\FinanceAccessService::class)->authorize($request->user(), $action);
            return $next($request);
        }
        if (in_array($section, ['warehouses', 'categories', 'products', 'consumption'], true)) {
            $inventory = app(\App\Services\Access\InventoryAccessService::class);
            $inventory->authorize($section);
            // Existing consumption supports list/create/store; historical write-offs are immutable.
            if ($section === 'consumption' && $request->route('id') !== null) abort(405);
            if ($request->route('id') !== null) $inventory->record($section, (int) $request->route('id'));

            return $next($request);
        }
        if ($section === 'entry_control') {
            $entry = app(\App\Services\Access\EntryControlAccessService::class);
            if (! $request->routeIs('entry-code.by-gym')) {
                $action = match (true) {
                    $request->isMethod('DELETE') => 'delete',
                    $request->isMethod('PATCH'), $request->routeIs('entry-code.edit') => 'update',
                    $request->isMethod('POST'), $request->routeIs('entry-code.create') => 'create',
                    default => 'view',
                };
                $entry->authorizeCodes(action: $action);
                if ($request->route('id') !== null) $entry->code((int) $request->route('id'), $action);
                if ($request->isMethod('POST') || $request->isMethod('PATCH')) {
                    if (is_numeric($request->input('gym_id'))) $entry->authorizeCodes((int) $request->input('gym_id'), $action);
                }
            }
            return $next($request);
        }
        if ($section === 'contact_notes' && $request->routeIs('contact-notes.lookup')) {
            abort_unless(app(SectionAccessService::class)->allows('contact_notes', $request->user())
                || app(\App\Services\People\MemberAccessService::class)->capabilities($request->user())['create'], 403);

            return $next($request);
        }
        $access = app(SectionAccessService::class);
        if ($section === 'partner_reports' && $request->route()->getActionMethod() === 'saveInvoiceSettings') {
            $access->reportActor($request->user(), 'partner_invoice_settings');
            return $next($request);
        }
        if ($section === 'schedules' && $request->routeIs('schedule.trainer_occupancy')) $section = 'trainer_occupancy';
        $access->authorize($section);
        if ($section === 'schedules') {
            if ($request->routeIs('schedule.create', 'schedule.store')) abort_unless($request->user()->gym_id !== null, 403);
            $mutation = ! $request->isMethod('GET');
            if ($access->trainerOnly() && ($mutation || $request->routeIs('schedule.create'))) abort(403);
            if ($request->route('id') !== null) $access->schedule((int) $request->route('id'), $mutation);
        }
        if ($section === 'trainers' && $request->route('id') !== null) {
            $trainer = $access->trainer((int) $request->route('id'));
            $method = $request->route()->getActionMethod();
            if (in_array($method, ['store', 'update'], true) && is_array($request->input('schedule_names'))) {
                foreach ($request->input('schedule_names') as $id) {
                    if (! is_numeric($id)) continue; // FormRequest validates malformed input.
                    abort_unless(\App\Models\ScheduleName::query()->whereKey($id)
                        ->whereHas('gymSchedules', fn ($q) => $q->where('gym_id', $trainer->gym_id))->exists(), 403);
                }
            }
        }
        if ($section === 'discounts' && $request->route('id') !== null) {
            $discount = Discount::query()->findOrFail($request->route('id'));
            $access->authorize('discounts', (int) $discount->gym_id);
        }
        return $next($request);
    }
}
