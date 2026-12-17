<?php

namespace App\Services\Turnstile;

use App\Events\TurnstileEntryDetected;
use App\Helpers\MyHelper;
use App\Interfaces\AttendanceSheets\AttendanceSheetInterface;
use App\Interfaces\Turnstile\CheckEntryCodeInterface;
use App\Interfaces\Turnstile\ClientIdFromTurnstileInterface;
use App\Models\AttendanceSheet;
use App\Models\Gym;
use App\Models\GymPerson;
use App\Models\GymSetting;
use App\Models\Person;
use App\Models\PersonMembership;
use App\Models\User;
use App\Services\People\GuestEntryService;
use App\Services\VisitorServices\VisitorServiceAccess;
use Carbon\Carbon;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class EntryExitSystemService
{
    private const LOCAL_TIMEZONE = 'Asia/Yerevan';

    public function __construct(
        protected ClientIdFromTurnstileInterface $turnstileRepository,
        protected CheckEntryCodeInterface $checkEntryCodeRepository,
        protected AttendanceSheetInterface $attendanceSheetRepository
    ) {}

    public function ees($data)
    {
        $clientId = $this->turnstileRepository->getClientId($data->mac);

        if (!$clientId) {
            Log::info('ees_invalid_mac', ['mac' => $data->mac ?? null]);

            return $this->deniedResponse('invalid mac', 'invalid_mac');
        }

        [$entryCode, $timestamp] = $this->parseEntryCode($data->entry_code);
        $entryCodeCandidates = $this->entryCodeCandidates(
            $entryCode,
            $data->entry_code_type ?? null
        );

        $deviceTime = $this->resolveDeviceTime($timestamp);

        $detectedAt = $deviceTime ?? now(self::LOCAL_TIMEZONE);
        $action = 'entry';

        $resolved = $this->resolveEesEntryCodeOwner(
            $entryCodeCandidates,
            (int) $clientId,
            $data->type ?? null,
            $data->auto_add ?? 0
        );

        if (!$resolved) {
            $payload = $this->makeSocketPayload([
                'status' => 'denied',
                'access_allowed' => false,
                'owner_type' => null,
                'action' => $action,
                'reason' => 'invalid_entry_code',
                'message' => 'Invalid entry code',
                'entry_code' => $entryCode,
                'client_id' => $clientId,
                'mac' => $data->mac ?? null,
                'detected_at' => $detectedAt->toDateTimeString(),
            ]);

            $this->broadcastEntryAttempt((int) $clientId, $payload);

            return $this->deniedResponse('denied', 'invalid_entry_code');
        }

        // Persist and broadcast the token that was actually found for this
        // turnstile's gym, rather than a possible binary representation sent
        // by the device.
        $entryCode = $resolved['entry_code']->token;
        $ownerType = $resolved['owner_type'];
        $owner = $resolved['owner'];
        $displayOwnerType = $this->displayOwnerType($ownerType, $owner);
        $selectedMembership = null;
        $selectedMemberships = collect();
        $selectedServiceUse = null;

        if ($ownerType === 'person' && $action === 'entry' && $owner->is_blocked) {
            $payload = $this->makeSocketPayload([
                'status' => 'denied',
                'access_allowed' => false,
                'owner_type' => $displayOwnerType,
                'action' => $action,
                'reason' => 'person_blocked',
                'message' => 'Person is blocked and cannot enter.',
                'person' => $this->personPayload($owner),
                'entry_code' => $entryCode,
                'client_id' => $clientId,
                'mac' => $data->mac ?? null,
                'detected_at' => $detectedAt->toDateTimeString(),
            ]);

            $this->broadcastEntryAttempt((int) $clientId, $payload);

            return $this->deniedResponse('denied', 'person_blocked', $displayOwnerType, $action);
        }
        if (
            $ownerType === 'person' &&
            $action === 'entry' &&
            !$this->hasActiveSubscription($owner, (int) $clientId, $detectedAt) &&
            !($owner->type !== 'guest' && app(VisitorServiceAccess::class)->canEnter($owner, (int) $clientId, $detectedAt))
        ) {
            $reason = $owner->type === 'guest'
                && app(GuestEntryService::class)->hasExhaustedGuestEntryLimit($owner, (int) $clientId, $detectedAt)
                    ? 'guest_entry_limit_reached'
                    : (app(VisitorServiceAccess::class)->hasSoldService($owner, (int) $clientId)
                        ? 'service_unavailable' : 'subscription_expired');
            $message = match ($reason) {
                'guest_entry_limit_reached' => __('backend_messages.guest_entry_limit_reached'),
                'service_unavailable' => __('visitor_services.entry_unavailable'),
                default => __('backend_messages.entry_denied_membership_has_expired_or_there_no_active_membership'),
            };

            $payload = $this->makeSocketPayload([
                'status' => 'denied',
                'access_allowed' => false,
                'owner_type' => $displayOwnerType,
                'action' => $action,
                'reason' => $reason,
                'message' => $message,
                'person' => $this->personPayload($owner),
                'entry_code' => $entryCode,
                'client_id' => $clientId,
                'mac' => $data->mac ?? null,
                'detected_at' => $detectedAt->toDateTimeString(),
            ]);

            $this->broadcastEntryAttempt((int) $clientId, $payload);

            Log::info('ees_entry_attempt', [
                'client_id' => $clientId,
                'entry_code' => $entryCode,
                'owner_type' => $ownerType,
                'owner_id' => $owner->id,
                'status' => 'denied',
                'reason' => $reason,
            ]);

            return $this->deniedResponse('denied', $reason, $displayOwnerType, $action);
        }

        $serviceOnly = $ownerType === 'person' && $action === 'entry'
            && $owner->type !== 'guest'
            && ! $this->hasActiveSubscription($owner, (int) $clientId, $detectedAt);
        if ($serviceOnly
            && app(VisitorServiceAccess::class)->activeUse($owner, (int) $clientId, $detectedAt)
            && ! app(VisitorServiceAccess::class)->availableSale($owner, (int) $clientId, $detectedAt)) {
            return $this->duplicateEntryResponse($owner, $action, $clientId, $entryCode, $detectedAt, [
                'reason' => 'service_session_active',
                'message' => 'Service session is already active.',
            ]);
        }
        if ($ownerType === 'person' && $action === 'entry' && $owner->type !== 'guest'
            && ($availableServices = app(VisitorServiceAccess::class)->selectableSales($owner, (int) $clientId, $detectedAt))
                ->isNotEmpty()
            && (! $serviceOnly || $availableServices->count() > 1)) {
            return $this->pendingServiceChoiceResponse($owner, (int) $clientId, $entryCode, $detectedAt, [
                'mac' => $data->mac ?? null,
                'scan_type' => $data->type ?? null,
                'online' => $data->online ?? null,
                'local_ip' => $data->local_ip ?? null,
            ]);
        }

        if ($ownerType === 'person' && $action === 'entry' && $owner->type !== 'guest'
            && $this->isDuplicatePersonEntryOnDetectedDate($owner, $action, $detectedAt, $clientId)
            && $this->hasUnusedMembershipForEntry($owner, (int) $clientId, $detectedAt)) {
            return $this->pendingServiceChoiceResponse($owner, (int) $clientId, $entryCode, $detectedAt, [
                'mac' => $data->mac ?? null,
                'scan_type' => $data->type ?? null,
                'online' => $data->online ?? null,
                'local_ip' => $data->local_ip ?? null,
            ]);
        }

        if (! $serviceOnly && $this->isDuplicatePersonEntryOnDetectedDate($owner, $action, $detectedAt, $clientId)) {
            return $this->duplicateEntryResponse($owner, $action, $clientId, $entryCode, $detectedAt, [
                'mac' => $data->mac ?? null,
                'scan_type' => $data->type ?? null,
                'online' => $data->online ?? null,
                'local_ip' => $data->local_ip ?? null,
                'detected_at' => $detectedAt->toDateTimeString(),
            ]);
        }

        if ($ownerType === 'person' && $action === 'entry') {
            $selectedMemberships = $this->resolveAutomaticMembershipsForEntry(
                $owner,
                (int) $clientId,
                $detectedAt,
                $action,
            );
            $selectedMembership = $selectedMemberships->first();
        }

        if (
            $ownerType === 'person' &&
            $action === 'entry' &&
            $selectedMemberships->isEmpty() &&
            $this->requiresManagerMembershipSelection($owner, (int) $clientId, $detectedAt)
        ) {
            $payload = $this->makeSocketPayload([
                'status' => 'success',
                'access_allowed' => true,
                'owner_type' => $displayOwnerType,
                'action' => $action,
                'message' => 'Person entry allowed',
                'person' => $this->personPayload($owner),
                'membership_activation_context' => $this->membershipSelectionContext($owner, (int) $clientId, $detectedAt),
                'pending_attendance_selection' => true,
                'entry_code' => $entryCode,
                'client_id' => $clientId,
                'mac' => $data->mac ?? null,
                'scan_type' => $data->type ?? null,
                'online' => $data->online ?? null,
                'local_ip' => $data->local_ip ?? null,
                'detected_at' => $detectedAt->toDateTimeString(),
            ]);

            $this->broadcastEntryAttempt((int) $clientId, $payload);

            return (object) [
                'message' => 'success',
                'result' => [
                    'access_allowed' => true,
                    'status' => 'success',
                    'owner_type' => $displayOwnerType,
                    'action' => $action,
                ],
            ];
        }

        $duplicateEntry = false;
        $attendance = DB::transaction(function () use (
            $owner,
            $clientId,
            $entryCode,
            $detectedAt,
            $data,
            $action,
            &$selectedMemberships,
            &$selectedServiceUse,
            $serviceOnly,
            &$duplicateEntry,
        ): ?AttendanceSheet {
            if ($owner instanceof Person) {
                $owner = Person::query()->lockForUpdate()->findOrFail($owner->id)->forGym($clientId);
                $gymLink = GymPerson::where('person_id', $owner->id)->where('gym_id', $clientId)->lockForUpdate()->first();
                if (! $gymLink || ($action === 'entry' && $gymLink->is_blocked) || ($serviceOnly && $gymLink->type === 'guest')) {
                    throw ValidationException::withMessages(['membership_ids' => 'This customer cannot enter this gym.']);
                }

                if (! $serviceOnly && $this->isDuplicatePersonEntryOnDetectedDate($owner, $action, $detectedAt, $clientId)) {
                    $duplicateEntry = true;

                    return null;
                }
            }

            if ($owner instanceof Person && $action === 'entry' && $selectedMemberships->isNotEmpty()) {
                $selectedMemberships = $selectedMemberships
                    ->map(fn(PersonMembership $membership) => $this->isGuestEntryPerson($owner)
                        ? app(GuestEntryService::class)->consumeVisit($owner, $membership, $detectedAt, true)
                        : $this->consumeMembershipVisit($membership, $detectedAt))
                    ->values();
            }

            $attendance = $this->attendanceSheetRepository->create([
                'relation_id' => $owner->id,
                'relation_type' => get_class($owner),
                'gym_id' => $clientId,
                'entry_code' => $entryCode,
                'date' => $detectedAt,
                'type' => $data->type ?? null,
                'direction' => $action,
                'online' => $data->online ?? null,
                'local_ip' => $data->local_ip ?? null,
                'mac' => $data->mac ?? null,

            ]);

            if ($selectedMemberships->isNotEmpty()) {
                $attendance->personMemberships()->sync($selectedMemberships->pluck('id')->all());
            }
            if ($serviceOnly) {
                $selectedServiceUse = app(VisitorServiceAccess::class)
                    ->useForEntry($owner, (int) $clientId, $detectedAt, $attendance);
                if (! $selectedServiceUse) {
                    throw ValidationException::withMessages(['service' => 'Service is no longer available.']);
                }
                $selectedServiceUse->load('sale');
            }

            return $attendance;
        });

        if ($duplicateEntry) {
            return $this->duplicateEntryResponse($owner, $action, $clientId, $entryCode, $detectedAt, [
                'mac' => $data->mac ?? null,
                'scan_type' => $data->type ?? null,
                'online' => $data->online ?? null,
                'local_ip' => $data->local_ip ?? null,
                'detected_at' => $detectedAt->toDateTimeString(),
            ]);
        }

        $selectedMembership = $selectedMemberships->first();

        $payload = $this->makeSocketPayload([
            'status' => 'success',
            'access_allowed' => true,
            'owner_type' => $displayOwnerType,
            'action' => $action,
            'message' => $ownerType === 'user' ? 'User entry allowed' : 'Person entry allowed',
            'person' => $ownerType === 'person' ? $this->personPayload($owner) : null,
            'user' => $ownerType === 'user' ? $this->userPayload($owner) : null,
            'membership_activation_context' => $ownerType === 'person'
                ? $this->membershipSelectionContext($owner, (int) $clientId, $detectedAt)
                : null,
            'entry_code' => $entryCode,
            'client_id' => $clientId,
            'mac' => $data->mac ?? null,
            'scan_type' => $data->type ?? null,
            'selected_service' => $selectedServiceUse ? [
                'sale_id' => $selectedServiceUse->visitor_service_sale_id,
                'name' => $selectedServiceUse->sale->name,
                'expires_at' => $selectedServiceUse->expires_at?->toDateTimeString(),
            ] : null,
            'selected_membership' => $selectedMembership ? $this->membershipPayload($selectedMembership) : null,
            'selected_memberships' => $selectedMemberships
                ->map(fn(PersonMembership $membership) => $this->membershipPayload($membership))
                ->values()
                ->all(),
            'attendance_id' => $attendance->id,
            'date' => $attendance->date,
            'detected_at' => $detectedAt->toDateTimeString(),
        ]);

        $this->broadcastEntryAttempt((int) $clientId, $payload);

        Log::info('ees_entry_attempt', [
            'client_id' => $clientId,
            'entry_code' => $entryCode,
            'owner_type' => $ownerType,
            'owner_id' => $owner->id,
            'status' => 'success',
            'reason' => 'success',
        ]);

        return (object) [
            'message' => 'success',
            'result' => [
                'access_allowed' => true,
                'status' => 'success',
                'owner_type' => $displayOwnerType,
                'action' => $action,
            ],
        ];
    }

    /**
     * Registers a scan coming from a keyboard-wedge RFID reader on the people page.
     * This intentionally does not use the public turnstile EES request or its MAC lookup.
     */
    public function manualScan(User $operator, string $rawEntryCode, string $direction): object
    {
        abort_unless(
            config('permission.teams')
                ? app(\App\Services\People\MemberAccessService::class)->capabilities($operator)['visits']
                    || app(\App\Services\Access\AccessService::class)->allows($operator, 'staff.attendance.record', $operator->gym)
                : $operator->hasRole('manager'),
            403,
            'You are not allowed to register a manual scan.'
        );

        $clientId = (int) $operator->gym_id;
        if ($clientId <= 0) {
            throw ValidationException::withMessages([
                'gym' => 'A gym must be assigned before using the manual scanner.',
            ]);
        }

        abort_unless(
            Gym::query()->whereKey($clientId)->value('entry_code_type') === Gym::DEFAULT_ENTRY_CODE_TYPE,
            403,
            'Manual scanning is available only for RFID gyms.'
        );

        $action = match ($direction) {
            'enter' => 'entry',
            'exit' => 'exit',
            default => throw ValidationException::withMessages(['direction' => 'Direction must be enter or exit.']),
        };

        [$entryCode, $timestamp] = $this->parseEntryCode($rawEntryCode);
        $entryCode = $this->normalizeEntryCode($entryCode, 'standart');
        $detectedAt = $this->resolveDeviceTime($timestamp) ?? now(self::LOCAL_TIMEZONE);
        $resolved = $this->resolveEntryCodeOwner($entryCode, $clientId, 'rfId', false);

        if (!$resolved) {
            $payload = $this->makeSocketPayload([
                'status' => 'denied',
                'access_allowed' => false,
                'owner_type' => null,
                'reason' => 'invalid_entry_code',
                'message' => 'Invalid entry code',
                'entry_code' => $entryCode,
                'client_id' => $clientId,
                'scan_type' => 'rfId',
                'manual_scan' => true,
                'detected_at' => $detectedAt->toDateTimeString(),
            ]);

            $this->broadcastEntryAttempt($clientId, $payload);

            return $this->deniedResponse('denied', 'invalid_entry_code', null, $action);
        }

        $ownerType = $resolved['owner_type'];
        $owner = $resolved['owner'];
        if ($owner instanceof Person) {
            app(\App\Services\People\MemberAccessService::class)->authorize($operator, 'members.visits.record', $owner);
        } elseif (config('permission.teams') && $owner instanceof User) {
            app(\App\Services\Users\ScopedStaffRoleService::class)->authorize($operator, 'staff.attendance.record', $owner);
        }
        $displayOwnerType = $this->displayOwnerType($ownerType, $owner);
        $selectedMemberships = collect();
        $selectedServiceUse = null;

        if ($ownerType === 'person' && $action === 'entry' && $owner->is_blocked) {
            $payload = $this->makeSocketPayload([
                'status' => 'denied',
                'access_allowed' => false,
                'owner_type' => $displayOwnerType,
                'action' => $action,
                'reason' => 'person_blocked',
                'message' => 'Person is blocked and cannot enter.',
                'person' => $this->personPayload($owner),
                'entry_code' => $entryCode,
                'client_id' => $clientId,
                'scan_type' => 'rfId',
                'manual_scan' => true,
                'detected_at' => $detectedAt->toDateTimeString(),
            ]);

            $this->broadcastEntryAttempt($clientId, $payload);

            return $this->deniedResponse('denied', 'person_blocked', $displayOwnerType, $action);
        }

        if ($ownerType === 'person' && $action === 'entry' && !$this->hasActiveSubscription($owner, $clientId, $detectedAt)
            && !($owner->type !== 'guest' && app(VisitorServiceAccess::class)->canEnter($owner, $clientId, $detectedAt))) {
            $reason = $this->isGuestEntryPerson($owner)
                && app(GuestEntryService::class)->hasExhaustedGuestEntryLimit($owner, $clientId, $detectedAt)
                ? 'guest_entry_limit_reached'
                : (app(VisitorServiceAccess::class)->hasSoldService($owner, (int) $clientId)
                    ? 'service_unavailable' : 'subscription_expired');
            $payload = $this->makeSocketPayload([
                'status' => 'denied',
                'access_allowed' => false,
                'owner_type' => $displayOwnerType,
                'reason' => $reason,
                'message' => match ($reason) {
                    'guest_entry_limit_reached' => 'No guest entries left for this membership.',
                    'service_unavailable' => __('visitor_services.entry_unavailable'),
                    default => 'Subscription expired or unavailable.',
                },
                'person' => $this->personPayload($owner),
                'entry_code' => $entryCode,
                'client_id' => $clientId,
                'scan_type' => 'rfId',
                'manual_scan' => true,
                'detected_at' => $detectedAt->toDateTimeString(),
            ]);

            $this->broadcastEntryAttempt($clientId, $payload);

            return $this->deniedResponse('denied', $reason, $displayOwnerType, $action);
        }

        $serviceOnly = $ownerType === 'person' && $action === 'entry'
            && $owner->type !== 'guest'
            && ! $this->hasActiveSubscription($owner, (int) $clientId, $detectedAt);
        $canRecordService = ! config('permission.teams')
            || app(\App\Services\Access\VisitorServiceAccessService::class)->capabilities($operator)['entry'];
        if ($serviceOnly) abort_unless($canRecordService, 403);

        if ($serviceOnly
            && app(VisitorServiceAccess::class)->activeUse($owner, (int) $clientId, $detectedAt)
            && ! app(VisitorServiceAccess::class)->availableSale($owner, (int) $clientId, $detectedAt)) {
            return $this->duplicateEntryResponse($owner, $action, $clientId, $entryCode, $detectedAt, [
                'reason' => 'service_session_active',
                'message' => 'Service session is already active.',
            ]);
        }
        if ($canRecordService && $ownerType === 'person' && $action === 'entry' && $owner->type !== 'guest'
            && ($availableServices = app(VisitorServiceAccess::class)->selectableSales($owner, (int) $clientId, $detectedAt))
                ->isNotEmpty()
            && (! $serviceOnly || $availableServices->count() > 1)) {
            return $this->pendingServiceChoiceResponse($owner, (int) $clientId, $entryCode, $detectedAt, [
                'scan_type' => 'rfId',
                'manual_scan' => true,
            ], $canRecordService);
        }

        if ($ownerType === 'person' && $action === 'entry' && $owner->type !== 'guest'
            && $this->isDuplicatePersonEntryOnDetectedDate($owner, $action, $detectedAt, $clientId)
            && $this->hasUnusedMembershipForEntry($owner, (int) $clientId, $detectedAt)) {
            return $this->pendingServiceChoiceResponse($owner, (int) $clientId, $entryCode, $detectedAt, [
                'scan_type' => 'rfId',
                'manual_scan' => true,
            ], $canRecordService);
        }

        if (! $serviceOnly && $this->isDuplicatePersonEntryOnDetectedDate($owner, $action, $detectedAt, $clientId)) {
            return $this->duplicateEntryResponse($owner, $action, $clientId, $entryCode, $detectedAt, [
                'scan_type' => 'rfId',
                'manual_scan' => true,
                'detected_at' => $detectedAt->toDateTimeString(),
            ]);
        }

        if ($ownerType === 'person' && $action === 'entry') {
            $selectedMemberships = $this->resolveAutomaticMembershipsForEntry(
                $owner,
                $clientId,
                $detectedAt,
                $action,
            );
        }

        if ($ownerType === 'person' && $action === 'exit') {
            $selectedMemberships = $this->resolveMembershipsForExit($owner, $clientId);
        }

        if (
            $ownerType === 'person' &&
            $action === 'entry' &&
            $selectedMemberships->isEmpty() &&
            $this->requiresManagerMembershipSelection($owner, $clientId, $detectedAt)
        ) {
            $payload = $this->makeSocketPayload([
                'status' => 'success',
                'access_allowed' => true,
                'owner_type' => $displayOwnerType,
                'action' => $action,
                'message' => 'Person entry allowed',
                'person' => $this->personPayload($owner),
                'membership_activation_context' => $this->membershipSelectionContext($owner, $clientId, $detectedAt),
                'pending_attendance_selection' => true,
                'entry_code' => $entryCode,
                'client_id' => $clientId,
                'scan_type' => 'rfId',
                'manual_scan' => true,
                'detected_at' => $detectedAt->toDateTimeString(),
            ]);

            $this->broadcastEntryAttempt($clientId, $payload);

            return (object) [
                'message' => 'success',
                'result' => [
                    'access_allowed' => true,
                    'status' => 'success',
                    'owner_type' => $displayOwnerType,
                    'action' => $action,
                ],
            ];
        }

        $duplicateEntry = false;
        $attendance = DB::transaction(function () use (
            $owner,
            $clientId,
            $entryCode,
            $detectedAt,
            $action,
            &$selectedMemberships,
            &$selectedServiceUse,
            $serviceOnly,
            &$duplicateEntry,
        ): ?AttendanceSheet {
            if ($owner instanceof Person) {
                $owner = Person::query()->lockForUpdate()->findOrFail($owner->id)->forGym($clientId);
                $gymLink = GymPerson::where('person_id', $owner->id)->where('gym_id', $clientId)->lockForUpdate()->first();
                if (! $gymLink || ($action === 'entry' && $gymLink->is_blocked) || ($serviceOnly && $gymLink->type === 'guest')) {
                    throw ValidationException::withMessages(['membership_ids' => 'This customer cannot enter this gym.']);
                }

                if (! $serviceOnly && $this->isDuplicatePersonEntryOnDetectedDate($owner, $action, $detectedAt, $clientId)) {
                    $duplicateEntry = true;

                    return null;
                }
            }

            if ($owner instanceof Person && $action === 'entry' && $selectedMemberships->isNotEmpty()) {
                $selectedMemberships = $selectedMemberships
                    ->map(fn(PersonMembership $membership) => $this->isGuestEntryPerson($owner)
                        ? app(GuestEntryService::class)->consumeVisit($owner, $membership, $detectedAt, true)
                        : $this->consumeMembershipVisit($membership, $detectedAt))
                    ->values();
            }

            $attendance = $this->attendanceSheetRepository->create([
                'relation_id' => $owner->id,
                'relation_type' => get_class($owner),
                'gym_id' => $clientId,
                'entry_code' => $entryCode,
                'date' => $detectedAt,
                'type' => 'rfId',
                'direction' => $action,

            ]);

            if ($selectedMemberships->isNotEmpty()) {
                $attendance->personMemberships()->sync($selectedMemberships->pluck('id')->all());
            }
            if ($serviceOnly) {
                $selectedServiceUse = app(VisitorServiceAccess::class)
                    ->useForEntry($owner, (int) $clientId, $detectedAt, $attendance);
                if (! $selectedServiceUse) {
                    throw ValidationException::withMessages(['service' => 'Service is no longer available.']);
                }
                $selectedServiceUse->load('sale');
            }

            return $attendance;
        });

        if ($duplicateEntry) {
            return $this->duplicateEntryResponse($owner, $action, $clientId, $entryCode, $detectedAt, [
                'scan_type' => 'rfId',
                'manual_scan' => true,
                'detected_at' => $detectedAt->toDateTimeString(),
            ]);
        }

        $selectedMembership = $selectedMemberships->first();
        $payload = $this->makeSocketPayload([
            'status' => 'success',
            'access_allowed' => true,
            'owner_type' => $displayOwnerType,
            'action' => $action,
            'message' => $ownerType === 'user' ? 'User entry allowed' : 'Person entry allowed',
            'person' => $ownerType === 'person' ? $this->personPayload($owner) : null,
            'user' => $ownerType === 'user' ? $this->userPayload($owner) : null,
            'membership_activation_context' => $ownerType === 'person'
                ? $this->membershipSelectionContext($owner, $clientId, $detectedAt)
                : null,
            'entry_code' => $entryCode,
            'client_id' => $clientId,
            'scan_type' => 'rfId',
            'manual_scan' => true,
            'selected_service' => $selectedServiceUse ? [
                'sale_id' => $selectedServiceUse->visitor_service_sale_id,
                'name' => $selectedServiceUse->sale->name,
                'expires_at' => $selectedServiceUse->expires_at?->toDateTimeString(),
            ] : null,
            'selected_membership' => $selectedMembership ? $this->membershipPayload($selectedMembership) : null,
            'selected_memberships' => $selectedMemberships
                ->map(fn(PersonMembership $membership) => $this->membershipPayload($membership))
                ->values()
                ->all(),
            'attendance_id' => $attendance->id,
            'date' => $attendance->date,
            'detected_at' => $detectedAt->toDateTimeString(),
        ]);

        $this->broadcastEntryAttempt($clientId, $payload);

        Log::info('manual_entry_scan', [
            'client_id' => $clientId,
            'entry_code' => $entryCode,
            'owner_type' => $ownerType,
            'owner_id' => $owner->id,
            'action' => $action,
        ]);

        return (object) [
            'message' => 'success',
            'result' => [
                'access_allowed' => true,
                'status' => 'success',
                'owner_type' => $displayOwnerType,
                'action' => $action,
            ],
        ];
    }

    private function parseEntryCode(string $raw): array
    {
        $parts = explode('#', $raw);

        return [
            $parts[0] ?? null,
            $parts[1] ?? null,
        ];
    }

    private function normalizeEntryCode($code, $type): ?string
    {
        if (!$code) {
            return null;
        }

        return $type === 'standart'
            ? $code
            : MyHelper::binaryToDecimal($code);
    }

    /**
     * A turnstile can send either an already stored token (for example "1")
     * or a binary RFID payload. Always try the literal token first: this is
     * essential when different gyms use the same short code. The converted
     * fallback preserves support for existing RFID readers.
     */
    private function entryCodeCandidates(?string $entryCode, ?string $entryCodeType): array
    {
        $entryCode = trim((string) $entryCode);

        if ($entryCode === '') {
            return [];
        }

        $normalized = $this->normalizeEntryCode($entryCode, $entryCodeType);

        return array_values(array_unique(array_filter([
            $entryCode,
            $normalized,
        ], fn (?string $candidate) => $candidate !== null && $candidate !== '')));
    }

    private function resolveEesEntryCodeOwner(array $entryCodeCandidates, int $clientId, ?string $type, mixed $autoAdd): ?array
    {
        foreach ($entryCodeCandidates as $entryCode) {
            $resolved = $this->resolveEntryCodeOwner($entryCode, $clientId, $type, 0);

            if ($resolved) {
                return $resolved;
            }
        }

        if (!$autoAdd || $entryCodeCandidates === []) {
            return null;
        }

        // Keep the legacy auto-add behavior for binary readers, while never
        // creating a literal code before all valid lookup candidates fail.
        return $this->resolveEntryCodeOwner(
            $entryCodeCandidates[array_key_last($entryCodeCandidates)],
            $clientId,
            $type,
            $autoAdd,
        );
    }

    private function resolveDeviceTime(mixed $timestamp): ?Carbon
    {
        if (!$timestamp) {
            return null;
        }

        if (is_numeric($timestamp)) {
            $timestamp = (int) $timestamp;
            $timestamp = $timestamp > 9999999999
                ? (int) floor($timestamp / 1000)
                : $timestamp;

            return Carbon::createFromTimestamp($timestamp, self::LOCAL_TIMEZONE);
        }

        try {
            return Carbon::parse((string) $timestamp, self::LOCAL_TIMEZONE);
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveEntryCodeOwner(?string $entryCode, int $clientId, ?string $type, mixed $autoAdd): ?array
    {
        if (!$entryCode) {
            return null;
        }

        $check = $this->checkEntryCodeRepository
            ->checkEntryCode($entryCode, $clientId, $type, $autoAdd);

        if (!$check->result) {
            return null;
        }

        $permission = $check->result
            ->entryPermissions()
            ->with('relation')
            ->where('status', 1)
            ->first();

        $owner = $permission?->relation;

        if (!$owner) {
            return null;
        }

        if ($owner instanceof User && (int) $owner->gym_id === $clientId) {
            return [
                'owner_type' => 'user',
                'owner' => $owner,
                'entry_code' => $check->result,
            ];
        }

        if ($owner instanceof Person) {
            $owner->load(['gyms' => fn ($gyms) => $gyms->where('gyms.id', $clientId)]);
            if ($owner->gyms->isEmpty()) {
                return null;
            }

            return [
                'owner_type' => 'person',
                'owner' => $owner->forGym($clientId),
                'entry_code' => $check->result,
            ];
        }

        return null;
    }

    private function pendingServiceChoiceResponse(
        Person $person,
        int $clientId,
        ?string $entryCode,
        Carbon $detectedAt,
        array $details,
        bool $includeServices = true,
    ): object {
        $payload = $this->makeSocketPayload(array_merge([
            'status' => 'success',
            'access_allowed' => true,
            'owner_type' => 'person',
            'action' => 'entry',
            'message' => 'Select a membership or service for this entry.',
            'person' => $this->personPayload($person),
            'membership_activation_context' => $this->membershipSelectionContext($person, $clientId, $detectedAt),
            'available_services' => $includeServices ? app(VisitorServiceAccess::class)->selectableSales($person, $clientId, $detectedAt)->all() : [],
            'pending_attendance_selection' => true,
            'entry_code' => $entryCode,
            'client_id' => $clientId,
            'detected_at' => $detectedAt->toDateTimeString(),
        ], $details));
        $this->broadcastEntryAttempt($clientId, $payload);

        return (object) [
            'message' => 'success',
            'result' => [
                'access_allowed' => true,
                'status' => 'success',
                'owner_type' => 'person',
                'action' => 'entry',
            ],
        ];
    }

    private function hasActiveSubscription(Person $person, int $clientId, Carbon $referenceTime): bool
    {
        return $this->validMembershipsForTurnstile($person, $clientId, $referenceTime)->isNotEmpty();
    }

    private function hasUnusedMembershipForEntry(Person $person, int $clientId, Carbon $referenceTime): bool
    {
        return $this->validMembershipsForTurnstile($person, $clientId, $referenceTime)
            ->contains(fn (PersonMembership $membership) =>
                ! $this->membershipAlreadyEnteredOnDate($membership, $referenceTime, $person->id));
    }

    public function finalizeTurnstileMembershipSelection(array $membershipIds, User $user, array $context): array
    {
        $membershipIds = array_values(array_unique(array_filter(
            array_map('intval', $membershipIds),
            fn(int $membershipId) => $membershipId > 0,
        )));

        if ($membershipIds === []) {
            throw ValidationException::withMessages(['membership_ids' => 'Select at least one membership.']);
        }

        $guestId = (int) ($context['guest_id'] ?? 0);
        if ($guestId > 0 && count($membershipIds) !== 1) {
            throw ValidationException::withMessages(['membership_ids' => 'Select exactly one membership for a guest entry.']);
        }

        if (($context['action'] ?? null) !== 'entry') {
            throw ValidationException::withMessages(['action' => 'Only entry actions can be finalized from turnstile selection.']);
        }

        $detectedAt = isset($context['detected_at'])
            ? Carbon::parse($context['detected_at'], self::LOCAL_TIMEZONE)
            : now(self::LOCAL_TIMEZONE);

        return DB::transaction(function () use ($membershipIds, $user, $context, $detectedAt, $guestId): array {
            $firstMembership = PersonMembership::query()
                ->whereKey($membershipIds[0])
                ->first();

            if (!$firstMembership) {
                throw ValidationException::withMessages(['membership_ids' => 'One or more selected memberships do not exist.']);
            }

            // Every entry flow locks the person before memberships. This keeps the
            // daily-entry check atomic and avoids a lock-order conflict with manual entry.
            $person = Person::query()->lockForUpdate()->findOrFail($guestId ?: $firstMembership->person_id)->forGym((int) $firstMembership->gym_id);
            $gymLink = GymPerson::where('person_id', $person->id)->where('gym_id', $firstMembership->gym_id)->lockForUpdate()->first();
            if (! $gymLink || $gymLink->is_blocked || ($gymLink->type === 'guest') !== ($guestId > 0)) {
                throw ValidationException::withMessages(['membership_ids' => 'This customer cannot enter this gym.']);
            }

            $memberships = PersonMembership::query()
                ->with(['person', 'membershipPlan.translations', 'membershipPlan.MembershipCategory.translations'])
                ->whereIn('id', $membershipIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if (count($membershipIds) !== $memberships->count()) {
                throw ValidationException::withMessages(['membership_ids' => 'One or more selected memberships do not exist.']);
            }

            $selected = collect($membershipIds)->map(fn(int $id) => $memberships->get($id));
            $first = $selected->first();

            foreach ($selected as $membership) {
                if ($membership->gym_id !== $first->gym_id
                    || ($guestId === 0 && $membership->person_id !== $first->person_id)
                    || ($guestId > 0 && !app(GuestEntryService::class)->isLinked($person, $membership))) {
                    throw ValidationException::withMessages(['membership_ids' => 'Selected memberships must belong to the same person and gym.']);
                }

                if (!$user->hasRole('owner') && (int) $membership->gym_id !== (int) $user->gym_id) {
                    abort(403, 'You are not allowed to register this entry.');
                }

                if (!$this->membershipIsValidForTurnstile($membership, $detectedAt)) {
                    throw ValidationException::withMessages(['membership_ids' => 'Every selected membership must be active and have visits remaining.']);
                }

                if ($this->membershipAlreadyEnteredOnDate($membership, $detectedAt, $person->id)) {
                    throw ValidationException::withMessages([
                        'membership_ids' => 'This membership already has an entry recorded for today.',
                    ]);
                }
            }

            if ($guestId === 0) {
                $automaticMemberships = $this->validMembershipsForTurnstile($person, (int) $first->gym_id, $detectedAt);
                $availableMembershipIds = $automaticMemberships
                    ->reject(fn (PersonMembership $membership) =>
                        $this->membershipAlreadyEnteredOnDate($membership, $detectedAt, $person->id))
                    ->pluck('id')->sort()->values()->all();
                if ($automaticMemberships->count() > 1
                    && $automaticMemberships->count() <= $this->automaticMembershipLimit((int) $first->gym_id, false)
                    && count($availableMembershipIds) > 1
                    && $availableMembershipIds !== collect($membershipIds)->sort()->values()->all()) {
                    throw ValidationException::withMessages([
                        'membership_ids' => 'All automatically selected memberships must be recorded together.',
                    ]);
                }
            }

            if ($guestId > 0 && $this->isDuplicatePersonEntryOnDetectedDate($person, 'entry', $detectedAt, (int) $first->gym_id)) {
                throw ValidationException::withMessages([
                    'membership_ids' => 'This person already has an entry recorded for this day.',
                ]);
            }

            $selected->whereIn('status', ['waiting', 'expired'])
                ->each(fn(PersonMembership $membership) => $this->activateWaitingMembership($membership, $detectedAt));

            $selected = $selected
                ->map(fn(PersonMembership $membership) => $guestId > 0
                    ? app(GuestEntryService::class)->consumeVisit($person, $membership, $detectedAt, true)
                    : $this->consumeMembershipVisit($membership->fresh([
                    'person',
                    'membershipPlan.translations',
                    'membershipPlan.MembershipCategory.translations',
                ]), $detectedAt))
                ->values();
            $primaryMembership = $selected->first();

            $attendance = $this->attendanceSheetRepository->create([
                'relation_id' => $person->id,
                'relation_type' => Person::class,
                'gym_id' => $primaryMembership->gym_id,
                'entry_code' => $context['entry_code'] ?? null,
                'date' => $detectedAt,
                'type' => $context['scan_type'] ?? null,
                'direction' => 'entry',
                'online' => $context['online'] ?? null,
                'local_ip' => $context['local_ip'] ?? null,
                'mac' => $context['mac'] ?? null,

            ]);
            $attendance->personMemberships()->sync($selected->pluck('id')->all());

            $membershipPayloads = $selected
                ->map(fn(PersonMembership $membership) => $this->membershipPayload($membership))
                ->all();

            return [
                'attendance_id' => $attendance->id,
                'membership' => $membershipPayloads[0],
                'memberships' => $membershipPayloads,
            ];
        });
    }

    private function detectNextAction(?string $ownerType, ?int $ownerId, int $clientId): string
    {
        if (!$ownerType || !$ownerId) {
            return 'unknown';
        }

        $relationType = $ownerType === 'person' ? Person::class : User::class;
        $lastAttendance = AttendanceSheet::query()
            ->where('gym_id', $clientId)
            ->where('relation_type', $relationType)
            ->where('relation_id', $ownerId)
            ->latest('date')
            ->latest('id')
            ->first();

        return $lastAttendance?->direction === 'entry' ? 'exit' : 'entry';
    }

    private function isDuplicatePersonEntryOnDetectedDate(User|Person $owner, string $action, Carbon $detectedAt, int $gymId): bool
    {
        if (!$owner instanceof Person || $action !== 'entry') {
            return false;
        }

        return AttendanceSheet::query()
            ->where('relation_type', Person::class)
            ->where('relation_id', $owner->id)
            ->where('gym_id', $gymId)
            ->where('direction', 'entry')
            ->whereDate('date', $detectedAt->copy()->timezone(self::LOCAL_TIMEZONE)->toDateString())
            ->exists();
    }

    private function duplicateEntryResponse(
        Person $person,
        string $action,
        int $clientId,
        ?string $entryCode,
        Carbon $detectedAt,
        array $details = [],
    ): object {
        $usedMemberships = $this->membershipsUsedForPersonEntryOnDetectedDate($person, $detectedAt, $clientId);
        $reason = $details['reason'] ?? 'entry_already_recorded_today';
        $message = $details['message'] ?? 'This person already has an entry recorded for this day.';

        Log::info('duplicate_person_entry_ignored', [
            'client_id' => $clientId,
            'entry_code' => $entryCode,
            'owner_type' => 'person',
            'owner_id' => $person->id,
            'action' => $action,
        ]);

        // The manager receives an information-only modal, without membership
        // selection or an action that could create a second daily entry.
        $this->broadcastEntryAttempt($clientId, $this->makeSocketPayload(array_merge([
            'status' => 'duplicate',
            'access_allowed' => true,
            'owner_type' => 'person',
            'action' => $action,
            'reason' => $reason,
            'message' => $message,
            'person' => $this->personPayload($person),
            'membership_activation_context' => null,
            'selected_membership' => $usedMemberships->first(),
            'selected_memberships' => $usedMemberships->all(),
            'entry_code' => $entryCode,
            'client_id' => $clientId,
            'duplicate_entry' => true,
        ], $details)));

        return (object) [
            'message' => $reason,
            'result' => [
                'access_allowed' => true,
                'status' => 'duplicate',
                'reason' => $reason,
                'owner_type' => 'person',
                'action' => $action,
            ],
        ];
    }

    private function membershipsUsedForPersonEntryOnDetectedDate(Person $person, Carbon $detectedAt, int $gymId)
    {
        return AttendanceSheet::query()
            ->with([
                'personMemberships.person:id,name,surname',
                'personMemberships.membershipPlan.translations',
                'personMemberships.membershipPlan.MembershipCategory.translations',
            ])
            ->where('relation_type', Person::class)
            ->where('relation_id', $person->id)
            ->where('gym_id', $gymId)
            ->where('direction', 'entry')
            ->whereDate('date', $detectedAt->copy()->timezone(self::LOCAL_TIMEZONE)->toDateString())
            ->latest('created_at')
            ->latest('id')
            ->get()
            ->flatMap(fn(AttendanceSheet $attendance) => $attendance->personMemberships)
            ->unique('id')
            ->map(fn(PersonMembership $membership) => $this->membershipPayload($membership))
            ->values();
    }

    private function broadcastEntryAttempt(int $clientId, array $payload): void
    {
        try {
            event(new TurnstileEntryDetected($clientId, $payload));
        } catch (BroadcastException $exception) {
            Log::warning('turnstile_broadcast_failed', [
                'client_id' => $clientId,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function makeSocketPayload(array $payload): array
    {
        $payload['person'] ??= null;
        $payload['user'] ??= null;
        $payload['owner'] ??= $payload['person'] ?? $payload['user'] ?? null;

        return $payload;
    }

    private function personPayload(Person $person): array
    {
        return [
            'id' => $person->id,
            'name' => $person->name,
            'surname' => $person->surname ?? null,
            'birth_date' => $person->birth_date ?? null,
            'phone' => $person->phone ?? null,
            'email' => $person->email ?? null,
            'type' => $person->type ?? null,
            'image' => $person->image ?? null,
        ];
    }

    private function displayOwnerType(string $ownerType, User|Person $owner): string
    {
        return $owner instanceof Person && $owner->type === 'guest'
            ? 'guest'
            : $ownerType;
    }

    private function isGuestEntryPerson(Person $person): bool
    {
        return $person->type === 'guest';
    }

    private function userPayload(User $user): array
    {
        $user->loadMissing('roles');

        return [
            'id' => $user->id,
            'name' => $user->name,
            'surname' => $user->surname ?? null,
            'email' => $user->email ?? null,
            'role' => $user->roles?->first()?->name,
        ];
    }

    private function deniedResponse(
        string $message,
        string $reason,
        ?string $ownerType = null,
        string $action = 'unknown'
    ): object {
        return (object) [
            'message' => $message,
            'result' => [
                'access_allowed' => false,
                'status' => 'denied',
                'reason' => $reason,
                'owner_type' => $ownerType,
                'action' => $action,
            ],
        ];
    }

    private function validMembershipsForTurnstile(Person $person, int $clientId, Carbon $referenceTime)
    {
        $referenceDate = $referenceTime->copy()->timezone(self::LOCAL_TIMEZONE)->toDateString();

        if ($person->type === 'guest') {
            return app(GuestEntryService::class)->availableMemberships($person, $clientId, $referenceTime);
        }

        $memberships = $person->memberships()
            ->with([
                'membershipPlan.translations',
                'membershipPlan.MembershipCategory.translations',
            ])
            ->where('gym_id', $clientId)
            // An old expiration process may leave status as expired.  For entry
            // validity, valid_at is the sole expiration source of truth.
            ->whereIn('status', ['active', 'waiting', 'expired'])
            ->where(function ($query) use ($referenceDate) {
                $query->whereNull('start_date')
                    ->orWhereDate('start_date', '<=', $referenceDate);
            })
            ->where(function ($query) use ($referenceDate) {
                $query->whereNull('valid_at')
                    ->orWhereDate('valid_at', '>=', $referenceDate);
            })
            ->orderByDesc('id')
            ->get()
            ->filter(fn(PersonMembership $membership) => $this->membershipHasVisitAvailableForEntry($membership, $referenceTime))
            ->values();

        return $memberships;
    }

    private function membershipIsValidForTurnstile(PersonMembership $membership, Carbon $referenceTime): bool
    {
        if (!in_array($membership->status, ['waiting', 'active', 'expired'], true)) {
            return false;
        }

        if ($membership->start_date && $membership->start_date->gt($referenceTime->copy()->startOfDay())) {
            return false;
        }

        if ($membership->valid_at && $membership->valid_at->lt($referenceTime->copy()->startOfDay())) {
            return false;
        }

        return $this->membershipHasVisitAvailableForEntry($membership, $referenceTime);
    }

    private function membershipSelectionContext(Person $person, int $clientId, Carbon $referenceTime): ?array
    {
        $memberships = $this->validMembershipsForTurnstile($person, $clientId, $referenceTime);

        if ($memberships->isEmpty()) {
            return null;
        }

        $activeMemberships = $memberships->where('status', 'active')->values()->all();
        $waitingMemberships = $memberships->where('status', 'waiting')->values()->all();
        $distinctPlanIds = $memberships
            ->pluck('membership_plan_id')
            ->filter()
            ->unique()
            ->values();
        $distinctCategoryIds = $memberships
            ->pluck('membershipPlan.membership_category_id')
            ->filter()
            ->unique()
            ->values();
        $selectionMemberships = $memberships
            ->reject(fn (PersonMembership $membership) =>
                $this->membershipAlreadyEnteredOnDate($membership, $referenceTime, $person->id))
            ->values();
        $guestEntry = $this->isGuestEntryPerson($person);

        return [
            'requires_manager_selection' => $selectionMemberships->count() > $this->automaticMembershipLimit($clientId, $guestEntry),
            'automatic_membership_limit' => $this->automaticMembershipLimit($clientId, $guestEntry),
            'eligible_membership_count' => $memberships->count(),
            'guest_entry' => $guestEntry,
            'has_multiple_plans' => $distinctPlanIds->count() > 1,
            'has_multiple_categories' => $distinctCategoryIds->count() > 1,
            'active_memberships' => collect($activeMemberships)->map(
                fn(PersonMembership $membership) => $this->membershipPayload($membership)
            )->values()->all(),
            'waiting_memberships' => collect($waitingMemberships)->map(
                fn(PersonMembership $membership) => $this->membershipPayload($membership)
            )->values()->all(),
            'selectable_memberships' => $selectionMemberships->map(
                fn(PersonMembership $membership) => $this->membershipPayload($membership)
            )->values()->all(),
        ];
    }

    private function resolveAutomaticMembershipsForEntry(Person $person, int $clientId, Carbon $referenceTime, string $action)
    {
        if ($action !== 'entry') {
            return collect();
        }

        $memberships = $this->validMembershipsForTurnstile($person, $clientId, $referenceTime);
        $selectionMemberships = $memberships->values();

        // The gym setting determines when a manager must choose memberships.
        $guestEntry = $this->isGuestEntryPerson($person);
        if ($selectionMemberships->isEmpty() || $selectionMemberships->count() > $this->automaticMembershipLimit($clientId, $guestEntry)) {
            return collect();
        }

        return $selectionMemberships
            ->map(function (PersonMembership $membership) use ($referenceTime) {
                if (in_array($membership->status, ['waiting', 'expired'], true)) {
                    $this->activateWaitingMembership($membership, $referenceTime);
                }

                return $membership->fresh([
                    'membershipPlan.translations',
                    'membershipPlan.MembershipCategory.translations',
                ]);
            })
            ->values();
    }

    private function activateWaitingMembership(PersonMembership $membership, Carbon $entryAt): void
    {
        $membership->update(app(\App\Services\MembershipSales\MembershipDateService::class)
            ->activationChanges($membership, $entryAt));
    }

    private function resolveMembershipsForExit(Person $person, int $clientId)
    {
        $lastEntryAttendance = AttendanceSheet::query()
            ->with('personMemberships')
            ->where('relation_id', $person->id)
            ->where('relation_type', Person::class)
            ->where('gym_id', $clientId)
            ->where('direction', 'entry')
            ->whereHas('personMemberships')
            ->latest('date')
            ->latest('id')
            ->first();

        if (!$lastEntryAttendance) {
            return collect();
        }

        return $lastEntryAttendance->personMemberships
            ->filter(fn (PersonMembership $membership) => $membership->person_id === $person->id
                || app(GuestEntryService::class)->isLinked($person, $membership))
            ->where('gym_id', $clientId)
            ->whereIn('status', ['active', 'waiting'])
            ->values();
    }

    private function requiresManagerMembershipSelection(Person $person, int $clientId, Carbon $referenceTime): bool
    {
        $memberships = $this->validMembershipsForTurnstile($person, $clientId, $referenceTime);

        $guestEntry = $this->isGuestEntryPerson($person);

        return $memberships->count() > $this->automaticMembershipLimit($clientId, $guestEntry);
    }

    private function automaticMembershipLimit(int $clientId, bool $guestEntry): int
    {
        return $guestEntry ? 1 : GymSetting::automaticMembershipLimitForGym($clientId);
    }

    private function consumeMembershipVisit(PersonMembership $membership, Carbon $entryAt): PersonMembership
    {
        if ($this->membershipAlreadyEnteredOnDate($membership, $entryAt)) {
            throw ValidationException::withMessages([
                'membership' => 'This membership already has an entry recorded for today.',
            ]);
        }

        if ($membership->visits_left !== null && (int) $membership->visits_left <= 0) {
            throw ValidationException::withMessages([
                'membership' => 'No visits left for this membership.',
            ]);
        }

        $usage = [
            'visits_used' => (int) $membership->visits_used + 1,
        ];

        if ($membership->visits_left !== null) {
            $usage['visits_left'] = (int) $membership->visits_left - 1;
        }

        $membership->update($usage);

        return $membership->fresh([
            'membershipPlan.translations',
            'membershipPlan.MembershipCategory.translations',
        ]);
    }

    private function membershipHasVisitAvailableForEntry(PersonMembership $membership, Carbon $entryAt): bool
    {
        return $membership->visits_left === null
            || (int) $membership->visits_left > 0
            || $this->membershipAlreadyEnteredOnDate($membership, $entryAt);
    }

    private function membershipAlreadyEnteredOnDate(PersonMembership $membership, Carbon $entryAt, ?int $entrantId = null): bool
    {
        $dayStart = $entryAt->copy()->timezone(self::LOCAL_TIMEZONE)->startOfDay();
        $dayEnd = $dayStart->copy()->addDay();

        return AttendanceSheet::query()
            ->where('relation_type', Person::class)
            ->where('relation_id', $entrantId ?? $membership->person_id)
            ->where('gym_id', $membership->gym_id)
            ->where('direction', 'entry')
            ->where('date', '>=', $dayStart)
            ->where('date', '<', $dayEnd)
            ->whereHas('personMemberships', fn($query) => $query->where('person_memberships.id', $membership->id))
            ->exists();
    }

    private function membershipPayload(PersonMembership $membership): array
    {
        $plan = $membership->membershipPlan;
        $category = $plan?->MembershipCategory;

        return [
            'id' => $membership->id,
            'person_id' => $membership->person_id,
            'membership_owner_name' => $membership->relationLoaded('person')
                ? trim(($membership->person?->name ?? '').' '.($membership->person?->surname ?? ''))
                : null,
            'status' => $membership->status,
            'start_date' => optional($membership->start_date)->toDateString() ?? $membership->start_date,
            'valid_at' => optional($membership->valid_at)->toDateString() ?? $membership->valid_at,
            'end_date' => optional($membership->end_date)->toDateString() ?? $membership->end_date,
            'membership_plan_id' => $membership->membership_plan_id,
            'membership_plan_name' => $plan?->name,
            'membership_category_id' => $plan?->membership_category_id,
            'membership_category_name' => $category?->name,
            'visits_left' => $membership->visits_left,
        ];
    }
}
