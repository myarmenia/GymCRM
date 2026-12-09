<?php

namespace App\Http\Controllers\Users;

use App\DTO\User\UserDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Requests\Users\StoreStaffAttendanceRequest;
use App\Services\EntryCodes\EntryCodeService;
use App\Services\Gyms\GymService;
use App\Services\Roles\RoleService;
use App\Services\Users\UserService;
use App\Services\Users\StaffAccessService;
use App\Services\Users\StaffAttendanceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class UserController extends Controller
{
    public function __construct(
            protected UserService $userService,
            protected RoleService $roleService,
            protected GymService $gymService,
            protected EntryCodeService $entryCodeService,
            protected StaffAttendanceService $staffAttendanceService,
            protected StaffAccessService $staffAccessService,

    )
    {

    }

    private function authorizeUserManagement(): void
    {
        $this->staffAccessService->authorizeManagement(Auth::user());
    }

    private function authorizeStaffAttendance(): void
    {
        abort_unless(
            Auth::user()?->hasAnyRole(['manager', 'sales_manager', 'owner', 'super_admin', 'admin', 'founder']),
            403,
            'You are not allowed to manage staff attendance.'
        );
    }

    // ========== list =====================
    public function list(Request $request){

        $authUser = Auth::user();
        $this->staffAccessService->authorizeList($authUser);
        $users = $this->userService->getAllPaginated($request->query());
        $roles = $this->roleService
            ->getUserListFilterRoles()
            ->map(fn ($role) => [
                'value' => $role->name,
                'label' => $role->name,
            ])
            ->values();

        return Inertia::render('Users/List', [
            'users' => $users,
            'roles' => $roles,
            'canViewGymColumn' => $authUser->hasRole('owner'),
        ]);
    }


    // ========== create =====================
    public function create()
    {
        $this->authorizeUserManagement();

      
        $user = Auth::user();
        $roles = $this->roleService->getAvailableRoles($user);
        $gyms = $this->gymService->getAll();
        $gyms = $user->hasRole('owner') ? $this->gymService->getAll() : [];

        $entryCodes =$user->hasAnyRole(['super_admin', 'sales_manager','admin']) ? $this->entryCodeService->getByGymId($user->gym_id ?? null) : [];
        
        return Inertia::render('Users/Create', [
                'roles' => $roles,
                'gyms' => $gyms,
                'canSelectGym' => $user->hasRole('owner'),
                'entryCodes' => $entryCodes,
            ]);
    }


    // ========== store =====================

    public function store(StoreUserRequest $request)
    {
        $this->authorizeUserManagement();

        $user = $this->userService->store(UserDTO::fromArray([
            ...$request->all(),
            'image' => $request->file('image'),
        ]));

        // Save entry code association if provided


        return redirect()
            ->route('user.edit', [
                'id' => $user->id,
                'locale' => app()->getLocale()
            ])
            ->with('success', 'User created successfully');
    }


    // ========== edit =====================

    public function edit($locale, $userId)
    {
        $this->authorizeUserManagement();

        $user = $this->userService->getById($userId);
        $authUser = Auth::user();
        $this->staffAccessService->authorizeManagement($authUser, $user);

        $roles = $this->roleService->getAvailableRoles($authUser);
        $gyms = $authUser->hasRole('owner') ? $this->gymService->getAll() : [];

        // Get the existing entry code id from user's entry_permissions (if any)
        $selectedEntryCodeId = $user->entryPermissions()->first()?->entry_code_id ?? null;

        return Inertia::render('Users/Edit', [
            'user' => $user,
            'roles' => $roles,
            'gyms' => $gyms,
            'canSelectGym' => $authUser->hasRole('owner'),
            'selectedEntryCodeId' => $selectedEntryCodeId,
        ]);
    }


    // ========== update =====================
    public function update(UpdateUserRequest $request)
    {
        $this->authorizeUserManagement();

        $existingUser = $this->userService->getById($request->id);

        $user = $this->userService->update($request->id, UserDTO::fromArray([
            ...$request->all(),
            'image' => $request->file('image') ?? $existingUser->image,
        ]));

        return redirect()->route(
            $this->staffAccessService->canViewList(Auth::user()->fresh()) ? 'user.list' : 'dashboard',
            ['locale' => app()->getLocale()],
        )
                        ->with('success', 'User updated successfully');
    }


    public function show($locale, $userId)
    {
        $this->authorizeStaffAttendance();

        $user = $this->userService->getById($userId);
        $authUser = Auth::user();

        // Կարող եք ավելացնել աութորիզացիա (օրինակ՝ միայն owner կամ sales_manager)
        // if ($authUser->cannot('view', $user)) abort(403);

        $roles = $user->roles->pluck('name')->toArray(); // միայն դերերի անուններ
        $selectedEntryCodeId = $user->entryPermissions()->first()?->entry_code_id ?? null;

        return Inertia::render('Users/Show', [
            'user' => $user,
            'roles' => $roles,
            'selectedEntryCodeId' => $selectedEntryCodeId,
            'lastAttendance' => $this->staffAttendanceService->lastAttendance($user),
            'canViewStaffList' => $this->staffAccessService->canViewList($authUser),
            'canSelectGym' => $authUser->hasRole('owner'), // եթե անհրաժեշտ է, կարող եք նաև gym-երի ցուցակը
        ]);
    }

    public function storeAttendance(StoreStaffAttendanceRequest $request, $locale, $userId)
    {
        $this->authorizeStaffAttendance();

        $user = $this->userService->getById($userId);
        $this->staffAttendanceService->store(
            $user,
            $request->validated('action'),
            $request->validated('manual_datetime'),
        );

        return back()->with('success', 'Staff attendance recorded successfully.');
    }
}
