<?php

namespace App\Http\Controllers\People;

use App\Support\ListPagination;
use App\DTO\People\PersonDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\People\StorePersonVisitRequest;
use App\Http\Requests\People\StorePersonRequest;
use App\Http\Requests\People\UpdatePersonRequest;
use App\Models\Gym;
use App\Models\ContactProfile;
use App\Models\Person;
use App\Models\VisitorServiceSale;
use App\Services\EntryCodes\EntryCodeService;
use App\Services\Gyms\GymService;
use App\Services\MembershipSales\ContactProfileService;
use App\Services\People\PersonService;
use App\Services\People\MemberAccessService;
use App\Services\People\PersonContactNoteService;
use App\Services\People\PersonVisitService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;
use Inertia\Inertia;

class PersonController extends Controller
{
    public function __construct(
        protected PersonService $personService,
        protected GymService $gymService,
        protected EntryCodeService $entryCodeService,
        protected PersonVisitService $personVisitService,
        protected PersonContactNoteService $personContactNoteService,
        protected ContactProfileService $contactProfileService,
    ) {}

    private function authorizePersonCreation(): void
    {
        if (config('permission.teams')) {
            $this->personService->authorizeMember('members.create');
            return;
        }
        abort_unless(
            Auth::user()?->hasAnyRole(['manager', 'sales_manager', 'super_admin', 'admin']),
            403,
            'You are not allowed to manage people.'
        );
    }

    private function authorizePersonManagement(): void
    {
        if (config('permission.teams')) {
            $this->personService->authorizeMember('members.block');
            return;
        }
        abort_unless(
            Auth::user()?->hasAnyRole(['sales_manager', 'super_admin', 'admin']),
            403,
            'You are not allowed to manage people.'
        );
    }

    private function authorizePersonEditing(): void
    {
        if (config('permission.teams')) {
            $this->personService->authorizeMember('members.update');
            return;
        }
        abort_unless(
            Auth::user()?->hasAnyRole(['manager', 'sales_manager', 'super_admin', 'admin']),
            403,
            'You are not allowed to manage people.'
        );
    }

    private function authorizePersonVisitManagement(): void
    {
        if (config('permission.teams')) {
            $this->personService->authorizeMember('members.visits.record');
            return;
        }
        abort_unless(
            Auth::user()?->hasAnyRole(['manager', 'sales_manager', 'super_admin','admin']),
            403,
            'You are not allowed to manage person visits.'
        );
    }

    public function list(Request $request)
    {
        $people = $this->personService->getAllPaginated($request->query(), ListPagination::size());
        $section = $request->query('section') === 'newcomers' ? 'newcomers' : 'clients';
        $this->personContactNoteService->loadLatestForPeople($people->getCollection(), $request->user());
        if (config('permission.teams')) {
            app(MemberAccessService::class)->decorate($people->getCollection(), $request->user());
            if (! $request->user()->hasRole('owner')) {
                $people->getCollection()->each(fn ($person) => $person->setRelation('gyms', $person->gyms->where('id', $request->user()->gym_id)->values()));
            }
        }
        if ($section === 'clients' && $people->getCollection()->isNotEmpty()
            && (! config('permission.teams') || app(\App\Services\Access\VisitorServiceAccessService::class)->capabilities($request->user())['view'])) {
            $now = Carbon::now('Asia/Yerevan');
            $today = $now->toDateString();
            $gymId = $request->user()->hasRole('owner') ? null : $request->user()->gym_id;
            $salesByPerson = VisitorServiceSale::query()
                ->whereIn('person_id', $people->getCollection()->pluck('id'))
                ->when($gymId, fn ($query) => $query->where('gym_id', $gymId))
                ->where('status', 'active')
                ->whereDate('starts_on', '<=', $today)
                ->whereDate('ends_on', '>=', $today)
                ->where(function ($query) use ($now) {
                    $query->whereNull('visits_limit')
                        ->orWhereColumn('visits_used', '<', 'visits_limit')
                        ->orWhereHas('uses', fn ($uses) => $uses
                            ->where('expires_at', '>', $now)
                            ->orWhere(fn ($recent) => $recent->whereNull('expires_at')
                                ->where('started_at', '>', $now->copy()->subSeconds(30))));
                })
                ->orderBy('ends_on')->orderBy('id')
                ->get(['id', 'person_id', 'name'])
                ->groupBy('person_id');
            $people->getCollection()->each(function (Person $person) use ($salesByPerson) {
                $person->setAttribute('active_visitor_services', $salesByPerson
                    ->get($person->id, collect())
                    ->map(fn ($sale) => ['id' => $sale->id, 'name' => $sale->name])
                    ->all());
            });
        }

        return ListPagination::render('People/List', [
            'people' => $people,
            'memberCapabilities' => config('permission.teams') ? app(MemberAccessService::class)->capabilities($request->user()) : null,
            'section' => $section,
            'entryCodeType' => Gym::query()
                ->whereKey($request->user()?->gym_id)
                ->value('entry_code_type'),
        ], 'people');
    }


    public function create(Request $request)
    {
        $this->authorizePersonCreation();

        $user = Auth::user();
        //dd( $user);
        $entryCodes =$this->entryCodeService->getByGymId($user->gym_id ?? null);
        $initialPhone = is_string($request->query('phone')) ? trim($request->query('phone')) : '';
        $contact = $initialPhone !== '' && $user->gym_id !== null
            ? $this->contactProfileService->forPhone((int) $user->gym_id, $initialPhone)
            : null;

        return Inertia::render('People/Create', [
            'canViewMembers' => config('permission.teams') ? app(MemberAccessService::class)->capabilities($user)['view'] : null,
            'initialGymId' => $user->gym_id,
            'entryCodes' => $entryCodes,
            'entryCodeType' => Gym::resolveEntryCodeType($user->gym?->entry_code_type),
            'initialPhone' => $initialPhone,
            'initialContact' => $contact ? [
                ...$contact->only(['name', 'surname', 'email', 'gender']),
                'birth_date' => $contact->birth_date?->format('Y-m-d'),
            ] : null,
        ]);
    }


    public function store(StorePersonRequest $request)
    {
        $this->authorizePersonCreation();

        $this->personService->store(PersonDTO::fromArray([
            ...$request->validated(),
            'image' => $request->file('image'),
        ]));

        return redirect()
            ->route($this->memberReturnRoute(), ['locale' => app()->getLocale()])
            ->with('success', 'Person created successfully');
    }

    public function createNewcomer(Request $request, string $locale, ContactProfile $contactProfile)
    {
        $this->authorizePersonCreation();
        abort_unless((int) $contactProfile->gym_id === (int) $request->user()->gym_id, 403);

        $user = $request->user();

        return Inertia::render('People/NewcomerCreate', [
            'contactProfileId' => $contactProfile->id,
            'canViewMembers' => config('permission.teams') ? app(MemberAccessService::class)->capabilities($user)['view'] : null,
            'initialGymId' => $user->gym_id,
            'entryCodes' => $this->entryCodeService->getByGymId($user->gym_id),
            'entryCodeType' => Gym::resolveEntryCodeType($user->gym?->entry_code_type),
            'initialPhone' => $contactProfile->phone_number,
            'initialContact' => [
                ...$contactProfile->only(['name', 'surname', 'email', 'gender']),
                'birth_date' => $contactProfile->birth_date?->format('Y-m-d'),
            ],
        ]);
    }

    public function storeNewcomer(StorePersonRequest $request, string $locale, ContactProfile $contactProfile)
    {
        $this->authorizePersonCreation();
        abort_unless((int) $contactProfile->gym_id === (int) $request->user()->gym_id, 403);

        $person = $this->personService->store(PersonDTO::fromArray([
            ...$request->validated(),
            'image' => $request->file('image'),
        ]));

        if (config('permission.teams') && ! $request->user()->hasAnyRole(['owner', 'super_admin', 'admin', 'manager', 'sales_manager'])) {
            return redirect()->route($this->memberReturnRoute(), ['locale' => app()->getLocale()]);
        }

        return redirect()->route('membership_sale.create', [
            'locale' => app()->getLocale(),
            'person' => $person->id,
            'single_visit' => 1,
        ])->with('success', 'Newcomer created successfully');
    }

    public function edit($locale, $id)
    {
        $this->authorizePersonEditing();

        $person = $this->personService->getById($id);
        $authUser = Auth::user();
        $this->personService->authorizeMember('members.update', (int) $id);

        // Authorization: sales_manager can only edit people belonging to his gym
        if ($authUser->hasRole('sales_manager') || $authUser->hasRole('super_admin') || $authUser->hasRole('admin')) {
            $personGymIds = $person->gyms->pluck('id')->toArray();
            
            if (!in_array($authUser->gym_id, $personGymIds)) {
                abort(403, 'You are not allowed to edit this person.');
            }
        }


        $gymId = null;
        if (config('permission.teams') || $authUser->hasAnyRole(['sales_manager', 'super_admin','admin'])) {
            $gymId = $authUser->gym_id;
        } else {
            $gymId = $authUser->gym_id;
        }

        $person->forGym((int) $gymId);
        $selectedEntryCodeId = $person->entryPermissions()->whereHas('entryCode', fn ($query) => $query->where('gym_id', $gymId))->first()?->entry_code_id;
        if (config('permission.teams') && ! $authUser->hasRole('owner')) {
            $person->setRelation('gyms', $person->gyms->where('id', $authUser->gym_id)->values());
        }
        $entryCodes =$this->entryCodeService->getByGymId($gymId , currentId: $selectedEntryCodeId);

        return Inertia::render('People/Edit', [
            'person' => $person,
            'canViewMembers' => config('permission.teams') ? app(MemberAccessService::class)->capabilities($authUser)['view'] : null,
            'initialGymId' => $gymId,
            'selectedEntryCodeId' => $selectedEntryCodeId,
            'entryCodes' => $entryCodes,
        ]);
    }

    // Ավելացրու $locale պարամետրը առաջին տեղում
    public function profile($locale, $id)
    {
        $data = $this->personService->profileData((int) $id, ListPagination::size('services_page'));

        $person = $data['person'];
        $payments = $person->membershipSales->flatMap->payments;
        $serviceSales = $data['visitorServiceSales'];
        unset($data['visitorServiceSales']);

        return ListPagination::render('People/Profile', [
            ...$data,
            ...$this->personContactNoteService->pageData($person, Auth::user(), ListPagination::size('notes_page')),
            'membershipHistory' => ListPagination::collection($person->memberships->map->only(['id']), 'memberships_page'),
            'paymentHistory' => ListPagination::collection($payments->map->only(['id']), 'payments_page'),
            'serviceHistory' => $serviceSales,
        ], 'membershipHistory', 'paymentHistory', 'serviceHistory', 'contactNotes');
    }

    public function storeProfileNote(Request $request, $locale, $id)
    {
        $person = $this->personService->profileData((int) $id)['person'];
        $this->personService->authorizeMember('members.notes.create', (int) $id);
        $data = $request->validate([
            'note' => ['required', 'string', 'max:10000'],
            'sales_manager_id' => ['nullable', 'integer'],
        ]);
        $this->personContactNoteService->create(
            $person,
            $request->user(),
            $data['note'],
            $data['sales_manager_id'] ?? null,
        );

        return back();
    }

    public function visitManagement($locale, $id)
    {
        $this->authorizePersonVisitManagement();

        return ListPagination::render(
            'People/VisitManagement',
            $this->personVisitService->pageData((int) $id, ListPagination::size()),
            'recentAttendances',
        );
    }

    public function update(UpdatePersonRequest $request, $locale, $id)
    {
        $this->authorizePersonEditing();

        $person = $this->personService->getById($id);
        $authUser = Auth::user();
        $this->personService->authorizeMember('members.update', (int) $id);

        if ($authUser->hasAnyRole(['sales_manager', 'super_admin','admin'])) {
            $personGymIds = $person->gyms->pluck('id')->toArray();
            
            if (!in_array($authUser->gym_id, $personGymIds)) {
                abort(403);
            }
        }

        $person = $this->personService->update($id, PersonDTO::fromArray([
            ...$person->only([
                'name', 'surname', 'email', 'phone', 'birth_date', 'gender',
                'passport_series', 'passport_issued_by', 'passport_issued_at', 'address',
            ]),
            'type' => $person->type,
            'entry_code_id' => $person->entryPermissions()
                ->whereHas('entryCode', fn ($query) => $query->where('gym_id', $authUser->gym_id))
                ->orderByDesc('status')->latest('id')->value('entry_code_id'),
            ...$request->validated(),
            'image' => $request->file('image') ?? $person->image,
        ]));
        return redirect()->route($this->memberReturnRoute(), ['locale' => app()->getLocale()])
                        ->with('success', 'Person updated successfully');
    }

    public function block($locale, $id)
    {
        $this->authorizePersonManagement();

        $person = $this->personService->getById($id);
        $authUser = Auth::user();
        $this->personService->authorizeMember('members.block', (int) $id);

        if ($authUser->hasAnyRole(['sales_manager', 'super_admin','admin'])) {
            $personGymIds = $person->gyms->pluck('id')->toArray();

            if (! in_array($authUser->gym_id, $personGymIds)) {
                abort(403);
            }
        }

        $this->personService->block((int) $id);

        return back();
    }

    public function storeVisit(StorePersonVisitRequest $request, $locale, $id)
    {
        $this->authorizePersonVisitManagement();

        $validated = $request->validated();

        $this->personVisitService->storeManualVisit(
            (int) $id,
            $validated['action'],
            $validated['membership_id'] ?? null,
            $validated['manual_datetime'],
        );

        return redirect()
            ->route('person.visits', ['locale' => app()->getLocale(), 'id' => $id])
            ->with('success', 'Visit saved successfully');
    }

    private function memberReturnRoute(): string
    {
        return ! config('permission.teams') || app(MemberAccessService::class)->capabilities(auth()->user())['view']
            ? 'person.list' : 'dashboard';
    }

    // public function destroy($locale, $id)
    // {
    //     $this->personService->delete($id);
    //     return redirect()->route('person.list', ['locale' => app()->getLocale()])
    //         ->with('success', 'Person deleted');
    // }
}
