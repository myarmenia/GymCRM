<?php

namespace App\Http\Controllers\Discount;

use App\Support\ListPagination;
use App\DTO\Discounts\DiscountDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\Discounts\StoreDiscountRequest;
use App\Http\Requests\Discounts\UpdateDiscountRequest;
use App\Models\MembershipPlan;
use App\Services\Discounts\DiscountService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class DiscountController extends Controller
{
    public function __construct(protected DiscountService $service)
    {
    }

    public function list(Request $request)
    {
        $discounts = $this->service->getAllPaginated(perPage: ListPagination::size(), filters: $request->query());

        return ListPagination::render('Discount/List', [
            'discounts' => $discounts,
            'membershipPlans' => $this->membershipPlans(),
        ], 'discounts');
    }

    public function create()
    {
        return Inertia::render('Discount/Create', [
            'membershipPlans' => $this->membershipPlans(),
        ]);
    }

    public function store(StoreDiscountRequest $request)
    {
        $discount = $this->service->store(DiscountDTO::fromArray($request->validated()));

        return redirect()
            ->route('discount.list', ['locale' => app()->getLocale()])
            ->with('success', __('backend_messages.discount_created_successfully'));
    }

    public function edit($locale, $id)
    {
        $discount = $this->service->getById($id);

        $discountTranslations = [];
        foreach ($discount->translations as $trans) {
            $discountTranslations[$trans->locale] = [
                'name' => $trans->name,
                'description' => $trans->description,
            ];
        }

        return Inertia::render('Discount/Edit', [
            'discount' => $discount,
            'membershipPlans' => $this->membershipPlans(),
            'selectedMembershipPlanIds' => $discount->membershipPlans->pluck('id')->values(),
            'discountTranslations' => $discountTranslations,
        ]);
    }

    public function update(UpdateDiscountRequest $request, $locale, $id)
    {
        $this->service->update($id, DiscountDTO::fromArray($request->validated()));

        return redirect()
            ->route('discount.list', ['locale' => app()->getLocale()])
            ->with('success', __('backend_messages.discount_updated_successfully'));
    }

    public function destroy($locale, $id)
    {
        $this->service->delete($id);

        return redirect()
            ->route('discount.list', ['locale' => app()->getLocale()])
            ->with('success', __('backend_messages.discount_deleted_successfully'));
    }

    protected function membershipPlans()
    {
        $user = Auth::user();

        return MembershipPlan::with('translations')
            ->when(!$user->hasRole('owner'), function ($query) use ($user) {
                $query->where('gym_id', $user->gym_id);
            })
            ->orderBy('id', 'desc')
            ->get();
    }
}
