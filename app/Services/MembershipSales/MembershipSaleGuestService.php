<?php

namespace App\Services\MembershipSales;

use App\Interfaces\MembershipSales\MembershipSaleInterface;
use App\Models\EntryCode;
use App\Models\EntryPermission;
use App\Models\Guest;
use App\Models\MembershipSale;
use App\Models\Person;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MembershipSaleGuestService
{
    public function __construct(
        protected MembershipSaleInterface $membershipSaleRepository,
    ) {}

    public function guestPageData(int $id): array
    {
        $membershipSale = $this->getById($id);
        $personMembership = $this->activePersonMembershipForGuests($membershipSale);

        if (! $personMembership) {
            throw ValidationException::withMessages([
                'person_membership_id' => $this->guestRequiresActiveMembershipMessage(),
            ]);
        }

        $personMembership->load([
            'person',
            'membershipPlan.translations',
            'guests.guest',
        ]);

        $guestSummary = $this->guestSummary($personMembership);

        return [
            'membershipSale' => $membershipSale,
            'personMembership' => $personMembership,
            'guests' => $personMembership->guests,
            'entryCodes' => $this->availableEntryCodes($membershipSale->gym_id),
            ...$guestSummary,
        ];
    }

    public function storeGuest(int $id, array $data): void
    {
        $phoneLock = Cache::lock('membership-sale-guest-phone:'.sha1((string) $data['phone']), 10);
        $phoneLock->block(5);

        DB::beginTransaction();

        try {
            $membershipSale = $this->getById($id);
            $personMembership = $this->activePersonMembershipForGuests($membershipSale, true);

            if (! $personMembership) {
                throw ValidationException::withMessages([
                    'person_membership_id' => $this->guestRequiresActiveMembershipMessage(),
                ]);
            }

            $guestPerson = $this->findOrCreateGuestPerson($data, $membershipSale);

            $alreadyAdded = $personMembership
                ->guests()
                ->where('guest_id', $guestPerson->id)
                ->exists();

            if ($alreadyAdded) {
                throw ValidationException::withMessages([
                    'guest_id' => $this->guestAlreadyAddedMessage(),
                ]);
            }

            Guest::query()->create([
                'guest_id' => $guestPerson->id,
                'person_id' => $personMembership->person_id,
                'person_membership_id' => $personMembership->id,
            ]);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            $phoneLock->release();
        }
    }

    public function lookupGuestPerson(int $id, string $phone): array
    {
        $membershipSale = $this->getById($id);

        $person = Person::query()
            ->where('phone', $phone)
            ->first();

        if (! $person) {
            return [
                'person' => null,
                'error' => null,
                'is_owner' => false,
            ];
        }

        if ((int) $person->id === (int) $membershipSale->person_id) {
            return [
                'person' => null,
                'error' => $this->ownerCannotBeGuestMessage(),
                'is_owner' => true,
            ];
        }

        app(\App\Services\People\MemberAccessService::class)->authorize(auth()->user(), 'members.update', $person);
        $entryCode = $this->personEntryCodePayload($person, $membershipSale->gym_id);

        return [
            'person' => [
                'id' => $person->id,
                'name' => $person->name,
                'surname' => $person->surname,
                'email' => $person->email,
                'phone' => $person->phone,
                'birth_date' => $person->birth_date ? (string) $person->birth_date : null,
                'gender' => $person->gender,
                'type' => $person->type,
                'entry_code_id' => $entryCode['id'] ?? null,
                'entry_code' => $entryCode,
            ],
            'error' => null,
            'is_owner' => false,
        ];
    }

    protected function getById(int $id): MembershipSale
    {
        $user = Auth::user();
        app(MembershipAccessService::class)->authorize('update', MembershipSale::query()->findOrFail($id));

        return $this->membershipSaleRepository
            ->query()
            ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                $query->where('gym_id', $user->gym_id);
            })
            ->findOrFail($id);
    }

    protected function activePersonMembershipForGuests(MembershipSale $membershipSale, bool $lock = false)
    {
        return $membershipSale
            ->personMemberships()
            ->where('status', 'active')
            ->where(function ($query) {
                $query->whereNull('start_date')
                    ->orWhereDate('start_date', '<=', today());
            })
            ->where(function ($query) {
                $query->whereNull('valid_at')
                    ->orWhereDate('valid_at', '>=', today());
            })
            ->where(function ($query) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', today());
            })
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    protected function guestSummary($personMembership): array
    {
        // These counters describe guest entries, not how many people may be
        // linked as guests. Linking a guest is deliberately unlimited here.
        $allowedGuestCount = (int) ($personMembership->guest_used ?? 0)
            + (int) ($personMembership->guest_left ?? 0);
        $usedGuestCount = (int) ($personMembership->guest_used ?? 0);

        return [
            'allowedGuestCount' => $allowedGuestCount,
            'usedGuestCount' => $usedGuestCount,
            'remainingGuestCount' => $personMembership->guest_left === null
                ? null
                : max((int) $personMembership->guest_left, 0),
        ];
    }

    protected function findOrCreateGuestPerson(array $data, MembershipSale $membershipSale): Person
    {
        $guest = Person::query()
            ->where('phone', $data['phone'])
            ->lockForUpdate()
            ->first();

        if ($guest) {
            app(\App\Services\People\MemberAccessService::class)->authorize(auth()->user(), 'members.update', $guest);
            if ((int) $guest->id === (int) $membershipSale->person_id) {
                throw ValidationException::withMessages([
                    'phone' => $this->ownerCannotBeGuestMessage(),
                ]);
            }

            if (! empty($data['email'])) {
                $emailExists = Person::query()
                    ->where('email', $data['email'])
                    ->where('id', '!=', $guest->id)
                    ->exists();

                if ($emailExists) {
                    throw ValidationException::withMessages([
                        'email' => $this->duplicatePersonEmailMessage(),
                    ]);
                }
            }

            $startingVersion = (int) $guest->version;
            $guest->fill([
                'name' => $data['name'],
                'surname' => $data['surname'] ?? null,
                'email' => $data['email'] ?? $guest->email,
                'birth_date' => $data['birth_date'] ?? null,
                'gender' => $data['gender'] ?? null,
            ]);
            $aggregateChanged = $guest->isDirty();
            $aggregateChanged = $this->syncGuestEntryCode(
                $guest,
                (int) $data['entry_code_id'],
                $membershipSale->gym_id,
            ) || $aggregateChanged;
            if ($membershipSale->gym_id) {
                $gymChanges = $guest->gyms()->syncWithoutDetaching([$membershipSale->gym_id]);
                $aggregateChanged = $gymChanges['attached'] !== []
                    || $gymChanges['updated'] !== []
                    || $aggregateChanged;
            }
            if ($aggregateChanged) {
                $guest->version = $startingVersion + 1;
                $guest->save();
            }
        } else {
            app(\App\Services\People\MemberAccessService::class)->authorize(auth()->user(), 'members.create');
            if (! empty($data['email']) && Person::query()->where('email', $data['email'])->exists()) {
                throw ValidationException::withMessages([
                    'email' => $this->duplicatePersonEmailMessage(),
                ]);
            }

            $guest = Person::query()->create([
                'name' => $data['name'],
                'surname' => $data['surname'] ?? null,
                'email' => $data['email'] ?? null,
                'password' => Hash::make(Str::random(16)),
                'phone' => $data['phone'],
                'type' => 'guest',
                'birth_date' => $data['birth_date'] ?? null,
                'gender' => $data['gender'] ?? null,
                'mobile_deleted' => false,
                'fcm_token' => null,
            ]);

            $this->syncGuestEntryCode($guest, (int) $data['entry_code_id'], $membershipSale->gym_id);
        }

        if ($guest->wasRecentlyCreated && $membershipSale->gym_id) {
            $guest->gyms()->syncWithoutDetaching([$membershipSale->gym_id]);
        }

        return $guest;
    }

    protected function currentPersonEntryPermission(Person $person, ?int $gymId = null): ?EntryPermission
    {
        return $person
            ->entryPermissions()
            ->when(config('permission.teams'), fn ($q) => $q->whereHas('entryCode', fn ($q) => $q->where('gym_id', $gymId)))
            ->with('entryCode.gym:id,name')
            ->where('status', true)
            ->latest('id')
            ->first()
            ?? $person
                ->entryPermissions()
            ->when(config('permission.teams'), fn ($q) => $q->whereHas('entryCode', fn ($q) => $q->where('gym_id', $gymId)))
                ->with('entryCode.gym:id,name')
                ->latest('id')
                ->first();
    }

    protected function personEntryCodePayload(Person $person, ?int $gymId = null): ?array
    {
        $entryPermission = $this->currentPersonEntryPermission($person, $gymId);
        $entryCode = $entryPermission?->entryCode;

        if (! $entryCode) {
            return null;
        }

        return [
            'id' => $entryCode->id,
            'token' => $entryCode->token,
            'gym_id' => $entryCode->gym_id,
            'type' => $entryCode->type,
            'gym' => $entryCode->gym ? [
                'id' => $entryCode->gym->id,
                'name' => $entryCode->gym->name,
            ] : null,
        ];
    }

    protected function syncGuestEntryCode(Person $guest, int $entryCodeId, ?int $gymId): bool
    {
        $currentEntryPermission = $this->currentPersonEntryPermission($guest, $gymId);
        $currentEntryCodeId = $currentEntryPermission?->entry_code_id;

        if ((int) $currentEntryCodeId === $entryCodeId) {
            return false;
        }

        $entryCode = $this->availableEntryCode($entryCodeId, $gymId);

        $guest->entryPermissions()
            ->when(config('permission.teams'), fn ($q) => $q->whereHas('entryCode', fn ($q) => $q->where('gym_id', $gymId)))
            ->delete();

        EntryPermission::query()->create([
            'entry_code_id' => $entryCode->id,
            'relation_type' => Person::class,
            'relation_id' => $guest->id,
            'status' => 1,
        ]);

        $entryCode->update(['activation' => true]);

        if ($currentEntryCodeId) {
            $stillUsed = EntryPermission::query()
                ->where('entry_code_id', $currentEntryCodeId)
                ->where('status', true)
                ->whereNull('deleted_at')
                ->exists();
            if (! $stillUsed) {
                EntryCode::query()
                    ->whereKey($currentEntryCodeId)
                    ->update(['activation' => false]);
            }
        }

        return true;
    }

    protected function availableEntryCodes(?int $gymId)
    {
        return EntryCode::query()
            ->where('gym_id', $gymId)
            ->where('status', true)
            ->where('activation', false)
            ->with('gym:id,name')
            ->orderBy('id', 'desc')
            ->get(['id', 'token', 'gym_id', 'type']);
    }

    protected function availableEntryCode(int $entryCodeId, ?int $gymId): EntryCode
    {
        $entryCode = EntryCode::query()
            ->where('id', $entryCodeId)
            ->where('gym_id', $gymId)
            ->where('status', true)
            ->where('activation', false)
            ->lockForUpdate()
            ->first();

        if (! $entryCode) {
            throw ValidationException::withMessages([
                'entry_code_id' => $this->entryCodeUnavailableMessage(),
            ]);
        }

        return $entryCode;
    }

    protected function ownerCannotBeGuestMessage(): string
    {
        return __('backend.membership_sales.guest_cannot_be_owner');
    }

    protected function guestRequiresActiveMembershipMessage(): string
    {
        return __('backend.membership_sales.guest_active_only');
    }

    protected function guestLimitReachedMessage(): string
    {
        return __('backend.membership_sales.guest_limit_reached');
    }

    protected function guestAlreadyAddedMessage(): string
    {
        return __('backend.membership_sales.guest_already_added');
    }

    protected function duplicatePersonEmailMessage(): string
    {
        return __('backend.membership_sales.email_already_exists');
    }

    protected function entryCodeUnavailableMessage(): string
    {
        return __('backend.membership_sales.entry_code_unavailable_create');
    }
}
