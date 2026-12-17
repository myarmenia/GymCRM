<?php

namespace App\Services\People;

use App\Interfaces\People\PersonInterface;
use App\Models\AttendanceSheet;
use App\Models\EntryCode;
use App\Models\EntryPermission;
use App\Models\Person;
use App\Models\VisitorServiceSale;
use App\Services\Audit\PersonAuditService;
use App\Services\EntryCodes\EntryCodeService;
use App\Services\FileUploadService;
use App\Services\Reminders\ReminderService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class PersonService
{
    public function __construct(
        protected PersonInterface $personRepository,
        protected FileUploadService $fileUploadService,
        protected ReminderService $reminderService,
        protected PersonAuditService $personAuditService,
        protected EntryCodeService $entryCodeService,
    ) {}

    public function getAllPaginated(array $filters = [])
    {
        app(MemberAccessService::class)->authorize(auth()->user(), 'members.view');

        return $this->personRepository->paginateForUser(auth()->user(), 10, $filters);
    }

    public function getById($id)
    {
        return $this->personRepository->findOrFail((int) $id, ['gyms']);
    }

    public function profileData(int $id): array
    {
        $user = Auth::user();
        $this->authorizeMember('members.profile.view', $id);

        $canViewMemberships = ! config('permission.teams') || app(\App\Services\MembershipSales\MembershipAccessService::class)->capabilities($user)['profile'];
        $person = Person::query()
            ->with([
                'gyms',
                'entryPermissions' => fn ($q) => $q->when(config('permission.teams') && ! $user->hasRole('owner'),
                    fn ($p) => $p->whereHas('entryCode', fn ($code) => $code->where('gym_id', $user->gym_id))),
                'entryPermissions.entryCode.gym:id,name',
                'memberships' => function ($query) use ($user, $canViewMemberships) {
                    $query->when(! $canViewMemberships, fn ($q) => $q->whereRaw('1 = 0'))->when(config('permission.teams') && ! $user->hasRole('owner'), fn ($q) => $q->where('gym_id', $user->gym_id))->latest('id');
                },
                'memberships.membershipPlan.translations',
                'memberships.gym.setting',
                'memberships.trainer',
                'memberships.freezes',
                'memberships.guests.guest',
                'memberships.membershipSale.membershipPlan.translations',
                'memberships.membershipSale.payments.paymentMethod.translations',
                'memberships.membershipSale.payments.cardType',
                'memberships.membershipSale.discounts.discount.translations',
                'membershipSales' => function ($query) use ($user, $canViewMemberships) {
                    $query->when(! $canViewMemberships, fn ($q) => $q->whereRaw('1 = 0'))->when(config('permission.teams') && ! $user->hasRole('owner'), fn ($q) => $q->where('gym_id', $user->gym_id))->latest('sold_at')->latest('id');
                },
                'membershipSales.membershipPlan.translations',
                'membershipSales.payments.paymentMethod.translations',
                'membershipSales.payments.cardType',
                'membershipSales.discounts.discount.translations',
            ])
            ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                $query->whereHas('gyms', function ($q) use ($user) {
                    $q->where('gyms.id', $user->gym_id);
                });
            })
            ->findOrFail($id);

        if (config('permission.teams') && ! $user->hasRole('owner')) {
            $person->setRelation('gyms', $person->gyms->where('id', $user->gym_id)->values());
        }

        $entryPermission = $person->entryPermissions
            ->sortByDesc('id')
            ->first(fn ($permission) => (bool) $permission->status)
            ?? $person->entryPermissions->sortByDesc('id')->first();

        $entries = AttendanceSheet::query()
            ->where('relation_type', Person::class)
            ->where('relation_id', $person->id)
            ->where('direction', 'entry')
            ->when(! $user->hasRole('owner'), fn ($query) => $query->where('gym_id', $user->gym_id));
        $monthStart = now('Asia/Yerevan')->startOfMonth();
        $lastEntry = (clone $entries)->orderByDesc('date')->orderByDesc('id')->first(['date']);

        return [
            'person' => $person,
            'visitorServiceSales' => VisitorServiceSale::query()
                ->when(config('permission.teams') && ! app(\App\Services\Access\VisitorServiceAccessService::class)->capabilities($user)['view'], fn ($q) => $q->whereRaw('1 = 0'))
                ->where('person_id', $person->id)
                ->when(! $user->hasRole('owner'), fn ($query) => $query->where('gym_id', $user->gym_id))
                ->latest('id')
                ->get(['id', 'name', 'price', 'starts_on', 'ends_on', 'pricing_type', 'duration_minutes', 'visits_used', 'visits_limit', 'status']),
            'entryCode' => $entryPermission?->entryCode,
            'visitStats' => [
                'total' => (clone $entries)->count(),
                'thisMonth' => (clone $entries)
                    ->where('date', '>=', $monthStart->toDateTimeString())
                    ->where('date', '<', $monthStart->copy()->addMonth()->toDateTimeString())
                    ->count(),
                'lastVisitAt' => $lastEntry?->date?->toIso8601String(),
            ],
            'reminderUsers' => $this->reminderService->usersForSelect($user),
            'defaultReminderRecipientIds' => $this->reminderService->defaultMembershipRecipients($user),
        ];
    }

    public function store($data)
    {
        app(MemberAccessService::class)->authorize(auth()->user(), 'members.create');
        $dataStore = $this->dataToArray($data);
        $uploadedImage = $data->image instanceof UploadedFile
            ? ($dataStore['image'] ?? null)
            : null;

        try {
            return DB::transaction(function () use ($data, $dataStore) {
                $entryCode = $this->resolveEntryCode($data);
                $person = $this->personRepository->create($dataStore);

                $this->syncGyms($person, assignManagerGym: true);
                EntryPermission::query()->create([
                    'entry_code_id' => $entryCode->id,
                    'relation_type' => Person::class,
                    'relation_id' => $person->id,
                    'status' => true,
                ]);
                $entryCode->update(['activation' => true]);
                $this->personAuditService->afterCreated($person);

                return $person;
            });
        } catch (Throwable $exception) {
            $this->deleteUploadedImage($uploadedImage);

            throw $exception;
        }
    }

    protected function resolveEntryCode($data): EntryCode
    {
        if ($data->entry_code_mode === 'new') {
            $gymId = (int) (Auth::user()?->gym_id ?? 0);
            $entryCodeToken = trim((string) $data->entry_code_token);

            if ($gymId === 0 || $entryCodeToken === '') {
                throw ValidationException::withMessages([
                    'entry_code_token' => __('backend_messages.entry_code_required'),
                ]);
            }

            return $this->entryCodeService->createForGym(
                $gymId,
                $entryCodeToken,
            );
        }

        if ($data->entry_code_id === null) {
            throw ValidationException::withMessages([
                'entry_code_id' => __('backend_messages.entry_code_required'),
            ]);
        }

        return $this->availableEntryCode((int) $data->entry_code_id);
    }

    public function update($id, $data)
    {
        $existing = $this->personRepository->findOrFail((int) $id, ['gyms']);
        app(MemberAccessService::class)->authorize(auth()->user(), 'members.update', $existing);
        $dataUpdate = $this->dataToArray($data, $existing);
        $uploadedImage = $data->image instanceof UploadedFile
            ? ($dataUpdate['image'] ?? null)
            : null;

        try {
            [$person, $oldImage] = DB::transaction(function () use ($id, $data, $dataUpdate) {
                /** @var Person $person */
                $person = Person::query()
                    ->with('gyms')
                    ->lockForUpdate()
                    ->findOrFail((int) $id);
                app(MemberAccessService::class)->authorize(auth()->user(), 'members.update', $person);
                $startingVersion = (int) $person->version;
                $oldImage = $person->image;

                $person->fill($dataUpdate);
                $sharedRootChanged = array_diff(
                    array_keys($person->getDirty()),
                    ['image', 'mobile_deleted', 'fcm_token', 'version', 'updated_at'],
                ) !== [];
                $gymChanged = $this->syncGyms($person);
                $permissionChanged = $this->syncEntryPermission(
                    $person,
                    $data->entry_code_id === null ? null : (int) $data->entry_code_id,
                );

                if ($sharedRootChanged || $gymChanged || $permissionChanged) {
                    $person->version = $startingVersion + 1;
                }

                if ($person->isDirty()) {
                    $person->save();
                }

                return [$person, $oldImage];
            });
        } catch (Throwable $exception) {
            $this->deleteUploadedImage($uploadedImage);

            throw $exception;
        }

        if ($uploadedImage !== null && $oldImage !== $uploadedImage) {
            $this->deleteUploadedImage($oldImage);
        }

        return $person;
    }

    protected function dataToArray($data, ?Person $person = null)
    {
        $array = $data->toArray();

        if (($array['image'] ?? null) instanceof UploadedFile) {

            $array['image'] = $this->fileUploadService->upload($array['image'], 'people/images');
        } elseif ($person) {
            $array['image'] = $array['image'] ?? $person->image;
        }

        // Hash password if present
        if (! empty($array['password'])) {
            $array['password'] = Hash::make($array['password']);
        } else {
            unset($array['password']);
        }

        return $array;
    }

    protected function availableEntryCode(int $entryCodeId, ?Person $person = null): EntryCode
    {
        $user = Auth::user();
        $entryCode = EntryCode::query()
            ->where('id', $entryCodeId)
            ->where('status', true)
            ->when($user->gym_id && (config('permission.teams') || ! $user->hasRole('manager')), function ($query) use ($user) {
                $query->where('gym_id', $user->gym_id);
            })
            ->lockForUpdate()
            ->first();

        $assignedElsewhere = $entryCode !== null
            && EntryPermission::query()
                ->where('entry_code_id', $entryCodeId)
                ->where('status', true)
                ->whereNull('deleted_at')
                ->when($person !== null, function ($query) use ($person): void {
                    $query->where(function ($other) use ($person): void {
                        $other
                            ->where('relation_type', '<>', $person->getMorphClass())
                            ->orWhere('relation_id', '<>', $person->id);
                    });
                })
                ->exists();
        $currentPersonOwnsCode = $entryCode !== null
            && $person !== null
            && EntryPermission::query()
                ->where('entry_code_id', $entryCodeId)
                ->where('relation_type', $person->getMorphClass())
                ->where('relation_id', $person->id)
                ->where('status', true)
                ->whereNull('deleted_at')
                ->exists();

        if (! $entryCode || $assignedElsewhere || ((bool) $entryCode->activation && ! $currentPersonOwnsCode)) {
            throw ValidationException::withMessages([
                'entry_code_id' => __('backend_messages.selected_entry_code_unavailable_create_one'),
            ]);
        }

        return $entryCode;
    }

    /**
     * Automatically assign gym(s) based on the authenticated user's role.
     * - sales_manager, super_admin, and admin: force person to belong to their own gym (user->gym_id)
     * - manager: assign their gym only when creating a new person
     * - other roles: do nothing (leave current gyms unchanged)
     */
    protected function syncGyms(Person $person, bool $assignManagerGym = false): bool
    {
        $user = Auth::user();

        if (config('permission.teams') && $assignManagerGym && $user->gym_id !== null) {
            $changes = $person->gyms()->syncWithoutDetaching([(int) $user->gym_id]);
            return $changes['attached'] !== [] || $changes['updated'] !== [];
        }
        if (config('permission.teams')) {
            return false;
        }

        if (
            ($assignManagerGym && $user->hasRole('manager')
                || $user->hasAnyRole(['sales_manager', 'super_admin', 'admin']))
            && $user->gym_id
        ) {
            $changes = $person->gyms()->syncWithoutDetaching([(int) $user->gym_id]);

            return $changes['attached'] !== [] || $changes['updated'] !== [];
        }

        return false;
    }

    protected function syncEntryPermission(Person $person, ?int $entryCodeId): bool
    {
        $scoped = config('permission.teams') && ! auth()->user()->hasRole('owner');
        $permissionsQuery = $person->entryPermissions()
            ->when($scoped, fn ($q) => $q->whereHas('entryCode', fn ($code) => $code->where('gym_id', auth()->user()->gym_id)));
        $permissions = (clone $permissionsQuery)
            ->whereNull('deleted_at')
            ->get();
        if (
            $entryCodeId !== null
            && $permissions->count() === 1
            && (int) $permissions->first()->entry_code_id === $entryCodeId
            && (bool) $permissions->first()->status
        ) {
            return false;
        }

        $entryCode = $entryCodeId === null
            ? null
            : $this->availableEntryCode($entryCodeId, $person);
        $oldEntryCodeIds = $permissions
            ->pluck('entry_code_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $permissionsQuery->delete();
        if ($entryCode !== null) {
            EntryPermission::query()->create([
                'entry_code_id' => $entryCode->id,
                'relation_type' => $person->getMorphClass(),
                'relation_id' => $person->id,
                'status' => true,
            ]);
            $entryCode->update(['activation' => true]);
        }

        foreach (array_diff($oldEntryCodeIds, $entryCodeId === null ? [] : [$entryCodeId]) as $oldId) {
            $this->releaseEntryCodeIfUnused($oldId);
        }

        return $permissions->isNotEmpty() || $entryCode !== null;
    }

    protected function releaseEntryCodeIfUnused(int $entryCodeId): void
    {
        $stillUsed = EntryPermission::query()
            ->where('entry_code_id', $entryCodeId)
            ->where('status', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $stillUsed) {
            EntryCode::query()->whereKey($entryCodeId)->update(['activation' => false]);
        }
    }

    public function authorizeMember(string $permission, ?int $id = null): void
    {
        if (! config('permission.teams')) {
            return;
        }
        $person = $id === null ? null : $this->getById($id);
        app(MemberAccessService::class)->authorize(auth()->user(), $permission, $person);
    }

    protected function deleteUploadedImage(?string $path): void
    {
        if ($path && Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }
}
