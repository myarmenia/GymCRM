<?php

namespace App\Http\Controllers\EntryCode;

use App\Support\ListPagination;
use App\Http\Controllers\Controller;
use App\Services\EntryCodes\EntryCodeService;
use App\Http\Requests\EntryCode\StoreEntryCodeRequest;
use App\Http\Requests\EntryCode\UpdateEntryCodeRequest;
use App\Models\EntryCode;
use App\Models\Gym;
use Inertia\Inertia;
use Illuminate\Http\Request;

class EntryCodeController extends Controller
{
    public function __construct(protected EntryCodeService $entryCodeService) {}

    public function list(Request $request)
    {
        $entryCodes = $this->entryCodeService->getAllPaginated(ListPagination::size(), $request->query());
        $gyms = $this->entryCodeService
            ->getGymsForCurrentUser()
            ->map(fn (Gym $gym) => [
                'value' => $gym->id,
                'label' => $gym->name,
            ])
            ->values();

        return ListPagination::render('EntryCode/List', [
            'entryCodes' => $entryCodes,
            'gyms' => $gyms,
        ], 'entryCodes');
    }
    


    public function getByGym($locale, $gymId, Request $request)
    {
        $validated = $request->validate(['current_id' => ['nullable', 'integer', 'min:1']]);
        $currentId = isset($validated['current_id']) ? (int) $validated['current_id'] : null;
        app(\App\Services\Access\EntryControlAccessService::class)->authorizeLookup((int) $gymId, $currentId);
        $entryCodes = $this->entryCodeService->getByGymId($gymId, $currentId);
        return response()->json($entryCodes);
    }

    public function create()
    {
        $gyms = $this->entryCodeService->getGymsForCurrentUser('create');
        $defaultGymId = null;
        $user = auth()->user();

        if (!$user->hasRole('owner')) {
            // Եթե user-ն ունի gym_id
            $defaultGymId = $user->gym_id ?? null;
            
            // Եթե user-ը gym_id-ն վերցվում է staff-ից
            // if (!$defaultGymId && $user->staff) {
            //     $defaultGymId = $user->staff->gym_id ?? null;
            // }
            
            // // Կամ եթե user-ը client_admin է
            // if (!$defaultGymId && $user->client) {
            //     $defaultGymId = $user->client->gym_id ?? null;
            // }
        }

        return Inertia::render('EntryCode/Create', [
            'gyms' => $gyms,
            'defaultGymId' => $defaultGymId,
        ]);
    }

    public function store(StoreEntryCodeRequest $request)
    {
        $this->entryCodeService->create($request->validated());

        return redirect()
            ->route($this->listRedirect(), ['locale' => app()->getLocale()])
            ->with('success', 'Entry code created!');
    }


    public function edit($locale, $id)
{
    $entryCode = $this->entryCodeService->find($id);
    $gyms = $this->entryCodeService->getGymsForCurrentUser('update');
    return Inertia::render('EntryCode/Edit', [
        'entryCode' => $entryCode,
        'gyms' => $gyms,
    ]);
}

    public function update(UpdateEntryCodeRequest $request, $locale, $id)
    {
        $this->entryCodeService->update($id, $request->validated());
        return redirect()
            ->route($this->listRedirect(), ['locale' => app()->getLocale()])
            ->with('success', 'Entry code updated!');
    }

    private function listRedirect(): string
    {
        return ! config('permission.teams') || app(\App\Services\Access\EntryControlAccessService::class)->allowsCodes()
            ? 'entry-code.list' : 'dashboard';
    }

    public function destroy($locale, $id)
    {
        $this->entryCodeService->delete($id);
        return redirect()
            ->route($this->listRedirect(), ['locale' => app()->getLocale()])
            ->with('success', 'Entry code deleted!');
    }
}
