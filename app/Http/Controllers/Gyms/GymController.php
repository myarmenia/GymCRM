<?php

namespace App\Http\Controllers\Gyms;

use App\Support\ListPagination;
use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Services\Gyms\GymService;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use App\Http\Requests\Gyms\StoreGymRequest;
use App\Http\Requests\Gyms\UpdateGymRequest;
class GymController extends Controller
{
    public function __construct(protected GymService $gymService) {}

    public function list()
    {
        $user = Auth::user();
        abort_unless($user?->hasAnyRole(['owner', 'founder']), 403);
        $isOwner = $user->hasRole('owner');
        abort_unless($isOwner || $user->gym_id, 403);

        if ($isOwner) {
            $pendingGymId = request()->session()->get('pending_gym_settings_id');
            $pendingGym = $pendingGymId ? Gym::query()->find($pendingGymId) : null;
            if ($pendingGym !== null && ! $pendingGym->setting()->exists()) {
                return redirect()->route('gym.settings.create', [
                    'locale' => request()->route('locale'),
                    'gym' => $pendingGym->id,
                ]);
            }
            request()->session()->forget('pending_gym_settings_id');
        }

        $gyms = $isOwner
            ? $this->gymService->getAllPaginated(ListPagination::size())
            : Gym::query()->whereKey($user->gym_id)->paginate(ListPagination::size());
        $gyms->getCollection()->load('setting');
        return ListPagination::render('Gyms/List', [
            'gyms' => $gyms,
            'canManageSettings' => $isOwner,
        ], 'gyms');
    }

    public function create()
    {
        $this->authorizeOwner();

        $availableLanguages = $this->gymService->availableLanguages();

        return Inertia::render('Gyms/Create', [
            'availableLanguages' => $availableLanguages,
            'selectedLanguageCodes' => $availableLanguages->pluck('code')->values()->all(),
        ]);
    }

    public function store(StoreGymRequest $request)
    {
        $this->authorizeOwner();

        $validated = $request->validated();
        $gym = $this->gymService->create($validated);
        $request->session()->put('pending_gym_settings_id', $gym->id);

        return redirect()
            ->route('gym.settings.create', ['locale' => $request->route('locale'), 'gym' => $gym->id])
            ->with('success', 'Gym created successfully!');
    }

    public function edit($locale, $id)
    {
        $this->authorizeOwner();

        $gym = $this->gymService->find($id);

        return inertia('Gyms/Edit', [
            'gym' => $gym,
            'availableLanguages' => $this->gymService->availableLanguages(),
            'selectedLanguageCodes' => $gym->languages
                ->filter(fn ($language) => (bool) $language->pivot->active)
                ->pluck('code')
                ->values()
                ->all(),
        ]);
    }

    public function update(UpdateGymRequest $request, $locale, $id)
    {
        $this->authorizeOwner();

        $validated = $request->validated();
        $this->gymService->update($id, $validated);

        return redirect()
            ->route('gym.list', ['locale' => app()->getLocale()])
            ->with('success', 'Gym updated successfully!');
    }


    private function authorizeOwner(): void
    {
        abort_unless(Auth::user()?->hasRole('owner'), 403);
    }
}
