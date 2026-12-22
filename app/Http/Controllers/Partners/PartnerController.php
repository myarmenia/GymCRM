<?php

namespace App\Http\Controllers\Partners;

use App\Support\ListPagination;
use App\Http\Controllers\Controller;
use App\Http\Requests\Partners\StorePartnerRequest;
use App\Http\Requests\Partners\UpdatePartnerRequest;
use App\Services\Partners\PartnerService;
use Inertia\Inertia;

class PartnerController extends Controller
{
    public function __construct(
        protected PartnerService $partnerService
    ) {}

    public function list()
    {
        $partners = $this->partnerService->all(ListPagination::size());
        
        return ListPagination::render('Partners/List', [
            'partners' => $partners,
            'partnerCapabilities' => $this->partnerService->capabilities()
        ], 'partners');
    }

    public function create()
    {
        $this->partnerService->authorize('partners.create');

        return Inertia::render('Partners/Create', ['canViewPartners' => $this->partnerService->capabilities()['view'] ?? true]);
    }

    public function store(StorePartnerRequest $request)
    {
        $partner = $this->partnerService->create($request->validated());

        $capabilities = $this->partnerService->capabilities();
        $route = ($capabilities['update'] ?? true) ? 'partner.edit'
            : (($capabilities['view'] ?? true) ? 'partner.list' : 'dashboard');

        return redirect()->route($route, [
            'locale' => app()->getLocale(),
            ...($route === 'partner.edit' ? ['id' => $partner->id] : []),
        ])->with('success', 'Partner created successfully.');
    }

    public function edit($locale, $id) 
    {    
        $partner = $this->partnerService->find($id);

        return Inertia::render('Partners/Edit', [
            'partner' => $partner,
            'canViewPartners' => $this->partnerService->capabilities()['view'] ?? true
        ]);
    }

    public function update(UpdatePartnerRequest $request, $locale, $id) 
    {
        $this->partnerService->update($id, $request->validated());
        
        return redirect()->route(($this->partnerService->capabilities()['view'] ?? true) ? 'partner.list' : 'dashboard', ['locale' => $locale])
            ->with('success', 'Partner updated successfully.');
    }
}