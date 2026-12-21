<?php

namespace App\Services\MembershipSales;

use App\Models\ContactNote;
use App\Models\ContactProfile;
use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ContactNoteOwnerResolver
{
    /** @return array{owner: ?User, formerOwnerDeleted: bool} */
    public function forPerson(Person $person, int $gymId): array
    {
        return $this->resolve((string) $person->phone, $gymId);
    }

    public function forPhone(string $phone, int $gymId, bool $lockForUpdate = false): ?User
    {
        return $this->resolve($phone, $gymId, $lockForUpdate)['owner'];
    }

    /** @return array{owner: ?User, formerOwnerDeleted: bool} */
    private function resolve(string $phone, int $gymId, bool $lockForUpdate = false): array
    {
        $phones = ContactNotePhone::variants($phone);
        if ($phones === []) {
            return ['owner' => null, 'formerOwnerDeleted' => false];
        }

        $profile = ContactProfile::query()
            ->with(['user' => fn ($users) => $users->withTrashed()])
            ->where('gym_id', $gymId)
            ->where('phone_normalized', ContactNotePhone::canonical($phone))
            ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
            ->first();
        // A related phone shares the group's owner. The newest group note also
        // corrects profiles migrated from the old first-note ownership rule.
        $latestNote = ContactNote::query()
            ->with(['user' => fn ($users) => $users->withTrashed()])
            ->when($profile, fn ($query) => $query->whereHas('profile', fn ($profiles) => $profiles
                ->where('gym_id', $gymId)->where('group_uuid', $profile->group_uuid)))
            ->when(! $profile, fn ($query) => $query
                ->whereNull('contact_profile_id')
                ->whereIn(DB::raw(ContactNotePhone::normalizedSql('phone_number')), $phones)
                ->whereHas('user', fn ($users) => $users->withTrashed()->where('gym_id', $gymId)))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
            ->first();

        $owner = $latestNote?->user ?? $profile?->user;

        $belongsToGym = $owner !== null && (int) $owner->gym_id === $gymId;

        return [
            'owner' => $belongsToGym && ! $owner->trashed() && $owner->active
                && $owner->hasAnyRole(User::MEMBERSHIP_SELLER_ROLES) ? $owner : null,
            'formerOwnerDeleted' => $belongsToGym && $owner->trashed(),
        ];
    }
}
