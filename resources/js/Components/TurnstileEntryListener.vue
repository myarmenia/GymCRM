<script setup>
import { translate } from '/resources/js/trans'
import { usePage as useTranslationPage } from '@inertiajs/vue3'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { usePage } from "@inertiajs/vue3";
import { useToast } from "vue-toastification";

const translationPage = useTranslationPage()
const t = (key, replacements = {}) => translate(translationPage.props.translations, `app.${key}`, replacements)

const page = usePage();
const toast = useToast();

const currentLocale = computed(
    () => page.props.locale ?? page.props.lang ?? "hy",
);

const clientId = computed(
    () =>
        page.props.client_id ??
        page.props.clientId ??
        page.props.auth?.user?.client_id ??
        page.props.auth?.user?.gym_id ??
        page.props.auth?.client_id ??
        null,
);

const getRoleName = (role) => {
    if (!role) {
        return null;
    }

    if (typeof role === "string") {
        return role;
    }

    return role.name ?? role.role_name ?? null;
};

const userRoles = computed(() => {
    const roles =
        page.props.auth?.user?.roles ??
        page.props.auth?.roles ??
        page.props.user?.roles ??
        [];

    if (!Array.isArray(roles)) {
        return [];
    }

    return roles.map(getRoleName).filter(Boolean);
});

const userRole = computed(
    () =>
        getRoleName(page.props.auth?.user?.role) ??
        page.props.auth?.user?.role_name ??
        page.props.auth?.role_name ??
        getRoleName(page.props.auth?.role) ??
        getRoleName(page.props.user?.role) ??
        null,
);

const isManager = computed(
    () => userRole.value === "manager" || userRoles.value.includes("manager"),
);

const showEntryModal = ref(false);
const entryData = ref(null);
const entryDetail = ref(null);
const activatingMembershipId = ref(null);
const selectedMembershipIds = ref([]);
const selectedServiceId = ref(null);
const enteringServiceId = ref(null);
const entryQueue = ref([]);

let subscribedChannelName = null;

const isDenied = computed(() => {
    return (
        entryData.value?.status === "denied" ||
        entryData.value?.access_allowed === false
    );
});

const isDuplicateEntry = computed(
    () => ["entry_already_recorded_today", "service_session_active"].includes(entryData.value?.reason),
);

const modalTitle = computed(() => {
    if (entryData.value?.reason === 'service_session_active') {
        return t('visitor_services.recorded');
    }
    if (isDuplicateEntry.value) {
        return t('operations.entry_already_recorded_today');
    }

    if (isDenied.value) {
        return t('operations.entry_denied');
    }

    return entryData.value?.action === "exit"
        ? t('operations.exit_recorded')
        : t('operations.entry_allowed');
});

const actionLabel = computed(() => {
    if (entryData.value?.action === "exit") {
        return t('people.exit');
    }

    if (entryData.value?.action === "entry") {
        return t('auth.login');
    }

    return t('operations.unknown');
});

const reasonLabel = computed(() => {
    if (entryData.value?.reason === 'service_session_active') {
        return entryData.value?.message ?? '-';
    }
    if (isDuplicateEntry.value) {
        return t('operations.entry_already_recorded_today_message');
    }

    if (
        ["subscription_expired", "no_active_subscription"].includes(
            entryData.value?.reason,
        )
    ) {
        return t('operations.entry_denied_the_membership_has_expired_or_there_is_no_active_me');
    }

    if (entryData.value?.reason === "service_unavailable") {
        return t('visitor_services.unavailable');
    }
    if (entryData.value?.reason === "guest_entry_limit_reached") {
        return t('operations.guest_entry_limit_reached');
    }

    if (entryData.value?.reason === "invalid_entry_code") {
        return t('operations.entry_denied_the_entry_code_or_its_visitor_was_not_found');
    }

    return entryData.value?.message ?? t('operations.entry_denied');
});

const currentOwner = computed(() => {
    return (
        entryData.value?.person ??
        entryData.value?.user ??
        entryData.value?.owner ??
        null
    );
});

const ownerTypeLabel = computed(() => {
    // Every customer and guest is stored in the people table, so the backend
    // ownership relation is "person" for both. Display the business type the
    // manager needs to see instead.
    if (currentOwner.value?.type === "guest") {
        return t('people.guest');
    }

    return entryData.value?.owner_type ?? currentOwner.value?.type ?? "-";
});

const membershipSelectionContext = computed(() => {
    return entryData.value?.membership_activation_context ?? null;
});

const availableServices = computed(() => (page.props.visitorServiceCapabilities?.entry ?? true) ? (entryData.value?.available_services ?? []) : []);
const recordedService = computed(() => entryData.value?.selected_service ?? null);

const isGuestSelection = computed(() => Boolean(membershipSelectionContext.value?.guest_entry));

const membershipReferenceDate = computed(() => {
    const detectedAt = entryData.value?.detected_at ?? entryData.value?.date;

    return String(
        detectedAt ?? new Date().toLocaleDateString("en-CA", { timeZone: "Asia/Yerevan" }),
    ).slice(0, 10);
});

const membershipWarningDate = computed(() => {
    const [year, month, day] = membershipReferenceDate.value.split("-").map(Number);
    const date = new Date(Date.UTC(year, month - 1, day + 2));
    return date.toISOString().slice(0, 10);
});

const membershipAlertClass = (membership) => {
    const today = membershipReferenceDate.value;
    const startDate = membership?.start_date?.slice(0, 10);
    const endDate = membership?.end_date?.slice(0, 10);
    const validAt = membership?.valid_at?.slice(0, 10);
    const expiryDate = validAt ?? endDate;
    const isCurrent = ["waiting", "active", "frozen", "trainer_frozen"].includes(membership?.status)
        && (!startDate || startDate <= today)
        && (!expiryDate || expiryDate >= today);

    if (!isCurrent) return "bg-white";

    const nearEnd = expiryDate && expiryDate <= membershipWarningDate.value;
    const lowVisits = membership?.visits_left !== null
        && membership?.visits_left !== undefined
        && Number(membership.visits_left) <= 2;

    return nearEnd || lowVisits ? "entry-membership-expiring" : "bg-white";
};

const membershipIsExpiredForDetectedDate = (membership) => {
    const validUntil = membership?.valid_at;

    return Boolean(
        validUntil &&
        String(validUntil).slice(0, 10) < membershipReferenceDate.value,
    );
};

const membershipsValidForDetectedDate = (memberships = []) =>
    memberships.filter((membership) => !membershipIsExpiredForDetectedDate(membership));

const activeMemberships = computed(() => {
    return membershipsValidForDetectedDate(membershipSelectionContext.value?.active_memberships);
});

const waitingMemberships = computed(() => {
    return membershipsValidForDetectedDate(membershipSelectionContext.value?.waiting_memberships);
});

const selectableMemberships = computed(() => {
    return membershipsValidForDetectedDate(membershipSelectionContext.value?.selectable_memberships);
});

const groupAutomaticMemberships = computed(() => {
    const limit = Number(membershipSelectionContext.value?.automatic_membership_limit ?? 0);
    const eligibleCount = Number(membershipSelectionContext.value?.eligible_membership_count
        ?? selectableMemberships.value.length);

    return !isGuestSelection.value
        && selectableMemberships.value.length > 1
        && eligibleCount <= limit;
});

const toggleMembershipGroup = (checked) => {
    selectedMembershipIds.value = checked ? selectableMemberships.value.map((membership) => membership.id) : [];
    if (checked) selectedServiceId.value = null;
};

const toggleServiceOption = (serviceId, checked) => {
    selectedServiceId.value = checked ? serviceId : null;
    if (checked) selectedMembershipIds.value = [];
};

const recordGroupedEntry = () => {
    const service = availableServices.value.find((item) => item.id === selectedServiceId.value);
    if (service) return selectService(service);
    if (selectedMembershipIds.value.length) return selectMembership();
};

const recordedMemberships = computed(() => {
    const memberships = entryData.value?.selected_memberships;

    if (Array.isArray(memberships) && memberships.length) {
        return memberships;
    }

    return entryData.value?.selected_membership
        ? [entryData.value.selected_membership]
        : [];
});

const requiresManagerSelection = computed(() => {
    const selectionPending = entryData.value?.pending_attendance_selection
        ?? membershipSelectionContext.value?.requires_manager_selection;

    return Boolean(
        entryData.value?.action === "entry" &&
        selectionPending &&
        (selectableMemberships.value.length || availableServices.value.length),
    );
});

const formatMembershipPeriod = (membership) => {
    const startDate = membership?.start_date ?? "-";
    const endDate = membership?.valid_at ?? "-";

    return `${startDate} - ${endDate}`;
};

const formatBirthDate = (value) => {
    return value ? String(value).slice(0, 10) : "-";
};

const statusLabel = (status) => {
    if (status === "active") {
        return "active";
    }

    if (status === "waiting") {
        return "waiting";
    }

    return status ?? "-";
};

const pendingEntries = computed(() => {
    return [entryData.value, ...entryQueue.value].filter(Boolean);
});

const entryOwner = (entry) => {
    return entry?.person ?? entry?.user ?? entry?.owner ?? null;
};

const entryOwnerName = (entry) => {
    const owner = entryOwner(entry);
    return [owner?.name, owner?.surname].filter(Boolean).join(" ") || "-";
};

const entryActionLabel = (entry) => {
    return entry?.action === "exit" ? t('people.exit') : t('auth.login');
};

const selectPendingEntry = (entry) => {
    if (!entry || entry === entryData.value) {
        return;
    }

    const entryIndex = entryQueue.value.indexOf(entry);
    if (entryIndex === -1) {
        return;
    }

    const currentEntry = entryData.value;
    entryQueue.value.splice(entryIndex, 1, currentEntry);
    showNextEntry(entry);
};

const showNextEntry = (event) => {
    entryData.value = event;
    nextTick(() => {
        if (entryData.value === event && entryDetail.value) entryDetail.value.scrollTop = 0;
    });
    activatingMembershipId.value = null;
    selectedMembershipIds.value = [];
    selectedServiceId.value = null;
    enteringServiceId.value = null;
    showEntryModal.value = true;
};

const closeModal = () => {
    const nextEntry = entryQueue.value.shift();

    if (nextEntry) {
        showNextEntry(nextEntry);
        return;
    }

    showEntryModal.value = false;
    entryData.value = null;
    activatingMembershipId.value = null;
    selectedMembershipIds.value = [];
    selectedServiceId.value = null;
    enteringServiceId.value = null;
};

const selectMembership = async () => {
    const selectableIds = new Set(selectableMemberships.value.map((membership) => membership.id));
    const validSelectedIds = (groupAutomaticMemberships.value
        ? selectableMemberships.value.map((membership) => membership.id)
        : selectedMembershipIds.value)
        .filter((id) => selectableIds.has(id))
        .slice(0, isGuestSelection.value ? 1 : undefined);

    if (!selectedMembershipIds.value.length || !validSelectedIds.length || activatingMembershipId.value) {
        return;
    }

    const membershipId = validSelectedIds[0];
    activatingMembershipId.value = "multiple";

    try {
        const { data } = await axios.post(
            route("membership_sale.activate_waiting", {
                locale: currentLocale.value,
                id: membershipId,
            }),
            {
                membership_ids: validSelectedIds,
                guest_id: isGuestSelection.value ? currentOwner.value?.id : null,
                action: entryData.value?.action,
                detected_at: entryData.value?.detected_at ?? entryData.value?.date,
                entry_code: entryData.value?.entry_code,
                scan_type: entryData.value?.scan_type,
                online: entryData.value?.online,
                local_ip: entryData.value?.local_ip,
                mac: entryData.value?.mac,
            },
        );

        if (!data?.attendance_id) {
            throw new Error("Entry was not recorded.");
        }

        toast.success(t('operations.entry_recorded_for_the_selected_memberships'));
        closeModal();
    } catch (error) {
        toast.error(
            error?.response?.data?.message ??
                t('operations.could_not_activate_the_selected_membership'),
        );
    } finally {
        activatingMembershipId.value = null;
    }
};

const selectService = async (sale) => {
    if (!(page.props.visitorServiceCapabilities?.entry ?? true) || activatingMembershipId.value || enteringServiceId.value) return;
    enteringServiceId.value = sale.id;
    try {
        const { data } = await axios.post(route('visitor-services.sales.entry', {
            locale: currentLocale.value, sale: sale.id,
        }), {
            action: entryData.value?.action,
            detected_at: entryData.value?.detected_at ?? entryData.value?.date,
            entry_code: entryData.value?.entry_code,
            scan_type: entryData.value?.scan_type,
            online: entryData.value?.online,
            local_ip: entryData.value?.local_ip,
            mac: entryData.value?.mac,
        });
        if (!data?.attendance_id) throw new Error('Entry was not recorded.');
        toast.success(t('visitor_services.success'));
        closeModal();
    } catch (error) {
        toast.error(error?.response?.data?.message ?? t('operations.could_not_activate_the_selected_membership'));
    } finally {
        enteringServiceId.value = null;
    }
};

const leaveCurrentChannel = () => {
    if (!window.Echo || !subscribedChannelName) {
        return;
    }

    window.Echo.leave(`private-${subscribedChannelName}`);
    subscribedChannelName = null;
};

const subscribeToTurnstileChannel = () => {
    if (!isManager.value) {
        leaveCurrentChannel();
        entryQueue.value = [];
        closeModal();
        return;
    }

    const currentClientId = clientId.value;

    if (!currentClientId || !window.Echo) {
        return;
    }

    const channelName = `turnstile.${currentClientId}`;

    if (subscribedChannelName === channelName) {
        return;
    }

    leaveCurrentChannel();
    subscribedChannelName = channelName;

    window.Echo.private(channelName).listen(".entry.detected", (event) => {
        if (!isManager.value) {
            return;
        }

        // Staff scans are recorded by the API without manager interaction.
        if (event?.owner_type === "user") {
            return;
        }

        if (showEntryModal.value || entryData.value) {
            entryQueue.value.push(event);
            return;
        }

        showNextEntry(event);
    });
};

onMounted(() => {
    subscribeToTurnstileChannel();
});

watch([clientId, isManager], () => {
    subscribeToTurnstileChannel();
});

onBeforeUnmount(() => {
    leaveCurrentChannel();
});
</script>

<template>
    <div
        v-if="isManager && showEntryModal"
        class="modal fade show d-block"
        role="dialog"
        aria-modal="true"
        aria-labelledby="turnstile-entry-title"
        tabindex="-1"
        style="background: rgba(0, 0, 0, 0.5)"
    >
        <div class="modal-dialog modal-dialog-centered modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 id="turnstile-entry-title" class="modal-title">
                        {{ modalTitle }}
                    </h5>

                    <button
                        type="button"
                        class="btn-close"
                        @click="closeModal"
                    ></button>
                </div>

                <div class="modal-body p-0">
                    <div class="turnstile-entry-layout">
                        <aside class="turnstile-entry-list">
                            <div class="turnstile-entry-list__title">
                                {{ t('operations.entry_queue_count', { count: pendingEntries.length }) }}
                            </div>

                            <button
                                v-for="(entry, index) in pendingEntries"
                                :key="`${entry.entry_code}-${entry.detected_at}-${index}`"
                                type="button"
                                class="turnstile-entry-list__item"
                                :class="{ 'is-active': entry === entryData }"
                                @click="selectPendingEntry(entry)"
                            >
                                <span
                                    class="turnstile-entry-list__avatar"
                                    :class="entry.access_allowed === false ? 'is-denied' : 'is-allowed'"
                                >
                                    {{ entryOwnerName(entry).slice(0, 1) || "?" }}
                                </span>
                                <span class="turnstile-entry-list__content">
                                    <strong>{{ entryOwnerName(entry) }}</strong>
                                    <small>{{ entryActionLabel(entry) }} · {{ entry.entry_code || "-" }}</small>
                                    <small>{{ entry.detected_at || entry.date || "-" }}</small>
                                </span>
                            </button>
                        </aside>

                        <div v-if="entryData" ref="entryDetail" class="turnstile-entry-detail">
                        <div
                            class="alert mb-3"
                            :class="
                                isDuplicateEntry
                                    ? 'alert-warning'
                                    : isDenied
                                      ? 'alert-danger'
                                      : 'alert-success'
                            "
                        >
                            <div class="fw-semibold">
                                {{
                                    isDenied
                                        ? reasonLabel
                                        : entryData.message || t('operations.entry_allowed')
                                }}
                            </div>
                        </div>

                        <div class="d-flex align-items-center gap-3 mb-3">
                            <img
                                v-if="currentOwner?.image"
                                :src="`/storage/${currentOwner.image}`"
                                width="70"
                                height="70"
                                class="rounded-circle object-fit-cover"
                                :alt="t('ui.person')"
                            />

                            <div>
                                <h5 class="mb-1">
                                    {{ currentOwner?.name }}
                                    {{ currentOwner?.surname }}
                                </h5>

                                <div class="text-muted">
                                    {{ currentOwner?.phone || currentOwner?.email }}
                                </div>
                                <div class="text-muted small">
                                    {{ t('operations.birth_date_value', { date: formatBirthDate(currentOwner?.birth_date) }) }}
                                </div>
                            </div>
                        </div>

                        <p class="mb-1">
                            <strong>{{ t('people.entry_code') }}:</strong>
                            {{ entryData.entry_code }}
                        </p>

                        <p class="mb-1">
                            <strong>{{ t('operations.status') }}</strong>
                            <span
                                class="badge"
                                :class="
                                    isDuplicateEntry
                                        ? 'bg-label-warning'
                                        : isDenied
                                          ? 'bg-label-danger'
                                          : 'bg-label-success'
                                "
                            >
                                {{
                                    isDuplicateEntry
                                        ? t('operations.entry_already_recorded_today')
                                        : isDenied
                                          ? t('staff_reports.rejected')
                                          : t('staff_reports.allowed')
                                }}
                            </span>
                        </p>

                        <p class="mb-1">
                            <strong>{{ t('operations.action') }}</strong>
                            {{ actionLabel }}
                        </p>

                        <p class="mb-1">
                            <strong>{{ t('operations.date') }}</strong>
                            {{ entryData.detected_at || entryData.date }}
                        </p>

                        <p class="mb-0">
                            <strong>{{ t('staff_reports.type') }}</strong>
                            {{ ownerTypeLabel }}
                        </p>

                        <div
                            v-if="recordedMemberships.length && !requiresManagerSelection"
                            class="alert alert-info mt-4 mb-0"
                        >
                            <div class="fw-semibold mb-3">
                                {{ t('operations.selected_memberships') }}
                            </div>

                            <div class="d-flex flex-column gap-2">
                                <div
                                    v-for="membership in recordedMemberships"
                                    :key="`recorded-${membership.id}`"
                                    class="border rounded p-3"
                                    :class="membershipAlertClass(membership)"
                                >
                                    <div class="fw-semibold">
                                        {{ membership.membership_plan_name }}
                                    </div>
                                    <div v-if="membership.person_id !== currentOwner?.id && membership.membership_owner_name" class="small text-muted">
                                        {{ t('ui.owner') }}: {{ membership.membership_owner_name }}
                                    </div>
                                    <div class="small text-muted">
                                        {{ t('membership.category') }}: {{ membership.membership_category_name || "-" }}
                                    </div>
                                    <div class="small text-muted">
                                        {{ formatMembershipPeriod(membership) }}
                                    </div>
                                    <div class="small text-muted">
                                        {{ t('sales.remaining_visits') }}: {{ membership.visits_left ?? "-" }}
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div v-if="recordedService && !requiresManagerSelection" class="alert alert-info mt-3 mb-0">
                            <strong>{{ t('visitor_services.recorded') }}:</strong> {{ recordedService.name }}
                            <div v-if="recordedService.expires_at" class="small">
                                {{ t('visitor_services.session_end') }}: {{ recordedService.expires_at }}
                            </div>
                        </div>

                        <div
                            v-if="requiresManagerSelection"
                            class="alert alert-warning mt-4 mb-0"
                        >
                            <div class="fw-semibold mb-3">
                                {{ availableServices.length ? t('visitor_services.choose_entry') : t('operations.this_person_has_more_than_one_active_membership_select_the_membe') }}
                            </div>

                            <div
                                v-if="activeMemberships.length && !groupAutomaticMemberships"
                                class="mb-3"
                            >
                                <div class="small text-muted mb-2">
                                    {{ t('operations.already_active_memberships') }}
                                </div>

                                <div class="d-flex flex-column gap-2">
                                    <div
                                        v-for="membership in activeMemberships"
                                        :key="`active-${membership.id}`"
                                        class="border rounded p-2"
                                        :class="membershipAlertClass(membership)"
                                    >
                                        <div class="fw-semibold">
                                            {{ membership.membership_plan_name }}
                                        </div>
                                        <div v-if="membership.person_id !== currentOwner?.id && membership.membership_owner_name" class="small text-muted">
                                            {{ t('ui.owner') }}: {{ membership.membership_owner_name }}
                                        </div>
                                        <div class="small text-muted">
                                        {{ t('membership.category') }}: {{ membership.membership_category_name || "-" }}
                                        </div>
                                        <div class="small text-muted">
                                            {{ formatMembershipPeriod(membership) }}
                                        </div>
                                        <div class="small text-muted">
                                            {{ t('sales.remaining_visits') }}: {{ membership.visits_left ?? "-" }}
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div v-if="selectableMemberships.length">
                                <div class="small text-muted mb-2">
                                    {{ t('operations.memberships_available_for_selection') }}
                                </div>

                                <label v-if="groupAutomaticMemberships" class="border rounded p-3 bg-white d-flex justify-content-between align-items-center gap-3 mb-2">
                                    <span class="fw-semibold">{{ t('operations.memberships_available_for_selection') }} ({{ selectableMemberships.length }})</span>
                                    <span class="membership-select" :class="{ 'is-disabled': activatingMembershipId || enteringServiceId }">
                                        <input type="checkbox"
                                            :checked="selectedMembershipIds.length === selectableMemberships.length"
                                            :disabled="Boolean(activatingMembershipId || enteringServiceId)"
                                            @change="toggleMembershipGroup($event.target.checked)">
                                        <span class="membership-select__box" aria-hidden="true"></span>
                                    </span>
                                </label>
                                <div class="d-flex flex-column gap-2">
                                    <div
                                        v-for="membership in selectableMemberships"
                                        :key="`selectable-${membership.id}`"
                                        class="border rounded p-3"
                                        :class="membershipAlertClass(membership)"
                                    >
                                        <div
                                            class="d-flex justify-content-between align-items-start gap-3 flex-wrap"
                                        >
                                            <div>
                                                <div class="fw-semibold">
                                                    {{ membership.membership_plan_name }}
                                                </div>
                                                <div v-if="membership.person_id !== currentOwner?.id && membership.membership_owner_name" class="small text-muted">
                                                    {{ t('ui.owner') }}: {{ membership.membership_owner_name }}
                                                </div>
                                                <div class="small mb-1">
                                                    <span
                                                        class="badge"
                                                        :class="
                                                            membership.status === 'active'
                                                                ? 'bg-label-success'
                                                                : 'bg-label-info'
                                                        "
                                                    >
                                                        {{ statusLabel(membership.status) }}
                                                    </span>
                                                </div>
                                                <div class="small text-muted">
                                                    {{ t('membership.category') }}: {{ membership.membership_category_name || "-" }}
                                                </div>
                                                <div class="small text-muted">
                                                    {{ formatMembershipPeriod(membership) }}
                                                </div>
                                                <div class="small text-muted">
                                                    {{ t('sales.remaining_visits') }}: {{ membership.visits_left ?? "-" }}
                                                </div>
                                            </div>

                                            <label
                                                v-if="!groupAutomaticMemberships"
                                                class="membership-select"
                                                :class="{ 'is-disabled': activatingMembershipId }"
                                            >
                                                <input
                                                    v-model="selectedMembershipIds"
                                                    type="checkbox"
                                                    :value="membership.id"
                                                    :disabled="activatingMembershipId"
                                                    @change="isGuestSelection && selectedMembershipIds.includes(membership.id) && (selectedMembershipIds = [membership.id])"
                                                >
                                                <span class="membership-select__box" aria-hidden="true"></span>
                                            </label>
                                            <button
                                                type="button"
                                                class="btn btn-sm d-none"
                                                :class="
                                                    membership.status === 'active'
                                                        ? 'btn-outline-success'
                                                        : 'btn-primary'
                                                "
                                                :disabled="activatingMembershipId"
                                                @click="selectedMembershipIds = selectedMembershipIds.includes(membership.id) ? selectedMembershipIds.filter((id) => id !== membership.id) : [...selectedMembershipIds, membership.id]"
                                            >
                                                {{
                                                    activatingMembershipId === membership.id
                                                        ? t('operations.activating')
                                                        : membership.status === 'active'
                                                          ? t('people.select')
                                                          : t('operations.activate_and_select')
                                                }}
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div v-if="requiresManagerSelection && availableServices.length" class="mt-4">
                            <div class="fw-semibold mb-2">{{ t('visitor_services.choose_entry') }}</div>
                            <div class="d-flex flex-column gap-2">
                                <div v-for="service in availableServices" :key="'service-' + service.id"
                                    class="border rounded p-3 d-flex justify-content-between align-items-center gap-3">
                                    <div>
                                        <div class="fw-semibold">{{ service.name }}</div>
                                        <div class="small text-muted">
                                            {{ t('visitor_services.ends_on') }}: {{ service.ends_on }}
                                            ? {{ t('visitor_services.minutes') }}: {{ service.duration_minutes ?? '-' }}
                                            ? {{ t('visitor_services.remaining') }}: {{ service.visits_left ?? '?' }}
                                        </div>
                                    </div>
                                    <label v-if="groupAutomaticMemberships" class="membership-select"
                                        :class="{ 'is-disabled': enteringServiceId || activatingMembershipId }">
                                        <input type="checkbox" :checked="selectedServiceId === service.id"
                                            :disabled="Boolean(enteringServiceId || activatingMembershipId)"
                                            @change="toggleServiceOption(service.id, $event.target.checked)">
                                        <span class="membership-select__box" aria-hidden="true"></span>
                                    </label>
                                    <button v-else type="button" class="btn btn-primary btn-sm"
                                        :disabled="Boolean(enteringServiceId || activatingMembershipId)"
                                        @click="selectService(service)">
                                        {{ t('visitor_services.choose_service') }}
                                    </button>
                                </div>
                            </div>
                        </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <a
                        v-if="currentOwner?.id && ['person', 'guest'].includes(entryData?.owner_type)"
                        :href="route('person.profile', { locale: currentLocale, id: currentOwner.id })"
                        class="btn btn-outline-primary me-auto"
                        target="_blank"
                        rel="noopener"
                    >
                        {{ t('people.view_profile') }}
                    </a>
                    <button v-if="requiresManagerSelection && groupAutomaticMemberships" class="btn btn-primary"
                        :disabled="(!selectedMembershipIds.length && !selectedServiceId) || Boolean(activatingMembershipId || enteringServiceId)"
                        @click="recordGroupedEntry">
                        {{ selectedServiceId ? t('visitor_services.choose_service') : t('operations.record_entry_for_selected_memberships') }}
                    </button>
                    <button v-else-if="requiresManagerSelection && selectableMemberships.length" class="btn btn-primary" :disabled="!selectedMembershipIds.length || activatingMembershipId" @click="selectMembership">
                        {{ t('operations.record_entry_for_selected_memberships') }}
                    </button>
                    <button class="btn btn-secondary" @click="closeModal">
                        {{ t('confirm.close') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.entry-membership-expiring {
    background-color: rgba(234, 84, 85, 0.14) !important;
}

.turnstile-entry-layout {
    display: grid;
    grid-template-columns: 280px minmax(0, 1fr);
    min-height: 520px;
}

.turnstile-entry-list {
    background: #f7f8fc;
    border-right: 1px solid #e6e8ef;
    max-height: 72vh;
    overflow-y: auto;
    padding: 14px 10px;
}

.turnstile-entry-list__title {
    color: #566075;
    font-size: .78rem;
    font-weight: 700;
    letter-spacing: .04em;
    padding: 0 8px 10px;
    text-transform: uppercase;
}

.turnstile-entry-list__item {
    align-items: center;
    background: transparent;
    border: 0;
    border-radius: 10px;
    color: inherit;
    display: flex;
    gap: 10px;
    margin-bottom: 6px;
    padding: 10px 8px;
    text-align: left;
    transition: background-color .15s ease, box-shadow .15s ease;
    width: 100%;
}

.turnstile-entry-list__item:hover {
    background: #eef1fa;
}

.turnstile-entry-list__item.is-active {
    background: #fff;
    box-shadow: 0 2px 10px rgba(67, 89, 113, .12);
}

.turnstile-entry-list__avatar {
    align-items: center;
    background: #dff7e9;
    border-radius: 50%;
    color: #1a9b5a;
    display: inline-flex;
    flex: 0 0 34px;
    font-weight: 700;
    height: 34px;
    justify-content: center;
    width: 34px;
}

.turnstile-entry-list__avatar.is-denied {
    background: #fde1e3;
    color: #d5424f;
}

.turnstile-entry-list__content {
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.turnstile-entry-list__content strong,
.turnstile-entry-list__content small {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.turnstile-entry-list__content small {
    color: #7b8496;
    font-size: .75rem;
}

.turnstile-entry-detail {
    max-height: 72vh;
    overflow-y: auto;
    padding: 24px;
}

@media (max-width: 991.98px) {
    .turnstile-entry-layout {
        grid-template-columns: 1fr;
    }

    .turnstile-entry-list {
        border-bottom: 1px solid #e6e8ef;
        border-right: 0;
        max-height: 220px;
    }

    .turnstile-entry-detail {
        max-height: none;
    }
}

.membership-select {
    align-items: center;
    cursor: pointer;
    display: inline-flex;
    height: 24px;
    justify-content: center;
    margin: 0;
    width: 24px;
}

.membership-select.is-disabled {
    cursor: not-allowed;
    opacity: .6;
}

.membership-select input {
    opacity: 0;
    position: absolute;
}

.membership-select__box {
    background: #fff;
    border: 1px solid #d9dee7;
    border-radius: 5px;
    box-shadow: 0 1px 2px rgba(25, 42, 70, .08);
    display: block;
    height: 20px;
    position: relative;
    transition: background-color .15s ease, border-color .15s ease, box-shadow .15s ease;
    width: 20px;
}

.membership-select input:checked + .membership-select__box {
    background: #2f6fed;
    border-color: #2f6fed;
    box-shadow: 0 2px 5px rgba(47, 111, 237, .3);
}

.membership-select input:checked + .membership-select__box::after {
    border: solid #fff;
    border-width: 0 2px 2px 0;
    content: "";
    height: 9px;
    left: 7px;
    position: absolute;
    top: 3px;
    transform: rotate(45deg);
    width: 5px;
}

.membership-select input:focus-visible + .membership-select__box {
    box-shadow: 0 0 0 3px rgba(47, 111, 237, .24);
}
</style>
