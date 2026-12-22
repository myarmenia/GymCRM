<script setup>
import Pagination from '@/Components/Pagination.vue';
import { computed, onMounted, onUnmounted, ref, watch } from "vue";
import Index from "@/Layouts/Index.vue";
import { translate } from '/resources/js/trans'
import { Head, Link, useForm, usePage } from "@inertiajs/vue3";
import {
    formatDateTimeInYerevan,
    nowDateTimeLocalInYerevan,
} from "@/utils/yerevanDate";

const props = defineProps({
    canViewMembers: { type: Boolean, default: null },
    person: Object,
    memberships: Array,
    recentAttendances: Object,
    lastAttendance: {
        type: Object,
        default: null,
    },
});

const page = usePage();
const t = (key, replacements = {}) => translate(page.props.translations, `app.people.${key}`, replacements);
const currentLocale = computed(() => page.props.lang ?? page.props.locale ?? "hy");

const fullName = computed(() => {
    const name = props.person?.name ?? "";
    const surname = props.person?.surname ?? "";

    return `${name} ${surname}`.trim() || "-";
});

const imageUrl = computed(() => {
    if (!props.person?.image) {
        return null;
    }

    return props.person.image.startsWith("http")
        ? props.person.image
        : `/storage/${props.person.image}`;
});

const translatedName = (item) =>
    item?.translations?.find((translation) => translation.locale === currentLocale.value)?.name
    ?? item?.name
    ?? item?.slug
    ?? (item?.id ? `#${item.id}` : "-");

const membershipPlanName = (membership) => translatedName(membership?.membership_plan);
const membershipCategoryName = (membership) => translatedName(membership?.membership_plan?.membership_category);
const attendanceEntryNames = (attendance) => [
    ...(attendance?.person_memberships ?? [])
        .map(membershipPlanName)
        .filter((name) => name && name !== "-"),
    ...(attendance?.visitor_service_uses ?? [])
        .map((use) => use.sale?.name)
        .filter(Boolean),
].join(", ") || "-";

const membershipStatusLabel = (status) => ({
    waiting: t('waiting'),
    active: t('active'),
}[status] ?? status ?? "-");

const membershipStatusClass = (status) => ({
    waiting: "bg-label-info",
    active: "bg-label-success",
}[status] ?? "bg-label-secondary");

const directionLabel = (direction) => ({
    entry: t('entry'),
    exit: t('exit'),
}[direction] ?? direction ?? "-");

const directionClass = (direction) => ({
    entry: "bg-label-success",
    exit: "bg-label-secondary",
}[direction] ?? "bg-label-secondary");

const formatDateTime = (value) => formatDateTimeInYerevan(value);

const formatDateOnly = (value) => {
    if (!value) {
        return "-";
    }

    return String(value).slice(0, 10);
};

const membershipDurationLabel = (membership) => {
    const durationType = membership?.membership_plan?.duration_type;
    const durationValue = Number(membership?.membership_plan?.duration_value || 0);

    if (!durationType || !durationValue) {
        return t('unlimited');
    }

    if (durationType === "month") {
        return t('months_count', { count: durationValue });
    }

    if (durationType === "year") {
        return t('months_count', { count: durationValue * 12 });
    }

    if (durationType === "day") {
        return t('days_count', { count: durationValue });
    }

    if (durationType === "visit") {
        return t('visits_count', { count: durationValue });
    }

    return `${durationValue}`;
};

const insideNow = computed(() => props.lastAttendance?.direction === "entry");
const visitDateTime = ref(nowDateTimeLocalInYerevan());
const maxVisitDateTime = ref(nowDateTimeLocalInYerevan());
const refreshMaxVisitDateTime = () => { maxVisitDateTime.value = nowDateTimeLocalInYerevan(); };
const visitDateTimeIsFuture = computed(() => Boolean(visitDateTime.value && visitDateTime.value > maxVisitDateTime.value));
let currentTimeInterval;
onMounted(() => { currentTimeInterval = window.setInterval(refreshMaxVisitDateTime, 30_000); });
onUnmounted(() => { window.clearInterval(currentTimeInterval); });
const selectedMembershipId = ref(null);

const membershipIsExpiredForSelectedDate = (membership) => {
    const validUntil = membership?.valid_at;
    const selectedDate = String(visitDateTime.value ?? "").slice(0, 10);

    return Boolean(
        validUntil &&
        selectedDate &&
        String(validUntil).slice(0, 10) < selectedDate,
    );
};

const orderedMemberships = computed(() =>
    [...(props.memberships ?? [])].sort(
        (first, second) =>
            Number(membershipIsExpiredForSelectedDate(first)) -
            Number(membershipIsExpiredForSelectedDate(second)),
    ),
);

const entryForm = useForm({
    action: "entry",
    membership_id: null,
    manual_datetime: visitDateTime.value,
});
watch(visitDateTime, () => entryForm.clearErrors("manual_datetime"));

const submitEntry = (membershipId) => {
    refreshMaxVisitDateTime();
    entryForm.clearErrors();
    if (visitDateTimeIsFuture.value) {
        entryForm.setError("manual_datetime", t('future_entry_time'));
        return;
    }
    entryForm.action = "entry";
    entryForm.membership_id = membershipId;
    entryForm.manual_datetime = visitDateTime.value;
    entryForm.post(route("person.visits.store", {
        locale: currentLocale.value,
        id: props.person.id,
    }), {
        preserveScroll: true,
    });
};

</script>

<template>
    <Head :title="t('visits_management')" />

    <Index>
        <template #header>
            <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800 mb-1">
                        {{ t('visits_management') }}
                    </h2>
                    <div class="text-muted">{{ fullName }}</div>
                </div>
                <div class="d-flex gap-2 flex-wrap">
                    <Link
                        class="btn btn-label-secondary"
                        v-if="page.props.canViewMemberProfile !== false" :href="route('person.profile', { locale: currentLocale, id: person.id })"
                    >
                        {{ t('profile_short') }}
                    </Link>
                    <Link
                        class="btn btn-secondary"
                        v-if="canViewMembers !== false" :href="route('person.list', { locale: currentLocale })"
                    >
                        {{ t('back') }}
                    </Link>
                </div>
            </div>
        </template>

        <div class="card mb-4 overflow-hidden">
            <div class="card-body p-4">
                <div class="d-flex align-items-center gap-4 flex-wrap">
                    <div
                        v-if="imageUrl"
                        class="person-avatar-image"
                    >
                        <img :src="imageUrl" :alt="fullName">
                    </div>
                    <div
                        v-else
                        class="person-avatar-placeholder bg-primary text-white"
                    >
                        {{ fullName.slice(0, 1) }}
                    </div>

                    <div class="flex-grow-1">
                        <div class="d-flex align-items-center gap-2 flex-wrap mb-2">
                            <h3 class="mb-0">{{ fullName }}</h3>
                            <span
                                class="badge"
                                :class="insideNow ? 'bg-label-success' : 'bg-label-secondary'"
                            >
                                {{ insideNow ? t('inside') : t('outside') }}
                            </span>
                        </div>

                        <div class="d-flex gap-4 flex-wrap text-muted">
                            <span>
                                <i class="icon-base ti tabler-phone me-1"></i>
                                {{ person?.phone || "-" }}
                            </span>
                            <span>
                                <i class="icon-base ti tabler-mail me-1"></i>
                                {{ person?.email || "-" }}
                            </span>
                            <span>
                                <i class="icon-base ti tabler-calendar me-1"></i>
                                {{ person?.birth_date || "-" }}
                            </span>
                        </div>
                    </div>

                    <div v-if="false" class="action-panel">
                        <div class="mb-3">
                            <label class="form-label">{{ t('record_time') }}</label>
                            <input
                                v-model="visitDateTime"
                                type="datetime-local"
                                :max="maxVisitDateTime"
                                class="form-control"
                                @focus="refreshMaxVisitDateTime"
                            >
                            <div class="small text-muted mt-2">
                                {{ t('choose_entry_time') }}
                            </div>
                        </div>
                        <div class="text-muted small mb-1">{{ t('last_record') }}</div>
                        <div class="fw-semibold mb-3">
                            {{ lastAttendance ? directionLabel(lastAttendance.direction) : "-" }}
                        </div>
                        <div class="mb-3">
                            <label class="form-label">{{ t('membership') }}</label>
                            <select
                                v-model="selectedMembershipId"
                                class="form-select"
                                :disabled="!memberships.length"
                            >
                                <option :value="null" disabled>{{ t('membership') }}</option>
                                <option
                                    v-for="membership in memberships"
                                    :key="membership.id"
                                    :value="membership.id"
                                >
                                    {{ membershipPlanName(membership) }} — {{ membership.gym?.name || "-" }}
                                </option>
                            </select>
                        </div>
                        <div
                            v-if="entryForm.errors.manual_datetime || entryForm.errors.membership_id"
                            class="text-danger small mb-3"
                        >
                            {{ entryForm.errors.manual_datetime || entryForm.errors.membership_id }}
                        </div>
                        <button
                            type="button"
                            class="btn btn-primary w-100"
                            :disabled="entryForm.processing || !selectedMembershipId"
                            @click="submitEntry(selectedMembershipId)"
                        >
                            <span
                                v-if="entryForm.processing"
                                class="spinner-border spinner-border-sm me-2"
                            ></span>
                            {{ t('add_entry') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-12 col-xl-7">
                <div class="card h-100">
                    <div class="card-header">
                        <h5 class="mb-0">{{ t('active_subscriptions') }}</h5>
                    </div>
                    <div class="card-body">
                        <div
                            v-if="memberships.length"
                            class="d-flex flex-column gap-3"
                        >
                            <div
                                v-for="membership in orderedMemberships"
                                :key="membership.id"
                                class="membership-card"
                            >
                                <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap mb-3">
                                    <div>
                                        <h5 class="mb-1">{{ membershipPlanName(membership) }}</h5>
                                        <div v-if="membership.person_id !== person.id && membership.person" class="text-muted small">
                                            {{ membership.person.name }} {{ membership.person.surname }}
                                        </div>
                                        <div class="text-muted small">
                                            {{ membershipCategoryName(membership) }}
                                        </div>
                                    </div>
                                    <span
                                        class="badge"
                                        :class="membershipStatusClass(membership.status)"
                                    >
                                        {{ membershipStatusLabel(membership.status) }}
                                    </span>
                                </div>

                                <div class="row g-3 mb-3">
                                    <div class="col-md-6">
                                        <div class="metric-box">
                                            <div class="text-muted small">{{ t('valid_until') }}</div>
                                            <div class="fw-semibold">
                                                {{ formatDateOnly(membership.valid_at || membership.end_date) }}
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="metric-box">
                                            <div class="text-muted small">{{ t('visit_tracking') }}</div>
                                            <div class="fw-semibold">
                                                <span v-if="membership.visits_left === null">
                                                    {{ membershipDurationLabel(membership) }}
                                                </span>
                                                <span v-else>
                                                    {{ t('visits_left_used', { left: membership.visits_left, used: membership.visits_used ?? 0 }) }}
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">{{ t('entry_time') }}</label>
                                    <input
                                        v-model="visitDateTime"
                                        type="datetime-local"
                                        :max="maxVisitDateTime"
                                        class="form-control"
                                        @focus="refreshMaxVisitDateTime"
                                    >
                                    <div v-if="visitDateTimeIsFuture || entryForm.errors.manual_datetime" class="text-danger small mt-2">
                                        {{ entryForm.errors.manual_datetime || t('future_entry_time') }}
                                    </div>
                                    <div class="small text-muted mt-2">
                                        {{ t('choose_entry_time') }}
                                    </div>
                                </div>

                                <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
                                    <div class="small text-muted">
                                        {{ membership.gym?.name || "-" }}
                                    </div>
                                    <button
                                        type="button"
                                        class="btn btn-primary"
                                        :disabled="entryForm.processing || visitDateTimeIsFuture || membershipIsExpiredForSelectedDate(membership)"
                                        @click="submitEntry(membership.id)"
                                    >
                                        <span
                                            v-if="entryForm.processing && entryForm.membership_id === membership.id"
                                            class="spinner-border spinner-border-sm me-2"
                                        ></span>
                                        {{ t('add_entry') }}
                                    </button>
                                </div>
                                <div
                                    v-if="membershipIsExpiredForSelectedDate(membership)"
                                    class="text-danger small mt-2"
                                >
                                    {{ t('membership_expired') }}
                                </div>
                                <div
                                    v-if="entryForm.membership_id === membership.id && (entryForm.errors.manual_datetime || entryForm.errors.membership_id)"
                                    class="text-danger small mt-2"
                                >
                                    {{ entryForm.errors.manual_datetime || entryForm.errors.membership_id }}
                                </div>
                            </div>
                        </div>

                        <div
                            v-else
                            class="empty-state"
                        >
                            {{ t('no_active_memberships') }}
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-12 col-xl-5">
                <div class="card h-100">
                    <div class="card-header">
                        <h5 class="mb-0">{{ t('recent_visits') }}</h5>
                    </div>
                    <div class="card-body">
                        <TableScroll
                            v-if="recentAttendances.data.length"
                        >
                            <table class="table table-bordered align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>{{ t('date') }}</th>
                                        <th>{{ t('action') }}</th>
                                        <th>{{ t('visit_source') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="attendance in recentAttendances.data"
                                        :key="attendance.id"
                                    >
                                        <td>{{ formatDateTime(attendance.date) }}</td>
                                        <td>
                                            <span
                                                class="badge"
                                                :class="directionClass(attendance.direction)"
                                            >
                                                {{ directionLabel(attendance.direction) }}
                                            </span>
                                        </td>
                                        <td>
                                            {{ attendanceEntryNames(attendance) }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </TableScroll>

                        <div
                            v-else
                            class="empty-state"
                        >
                            {{ t('no_visits') }}
                        </div>
                        <Pagination :paginator="recentAttendances" list="recentAttendances" />
                    </div>
                </div>
            </div>
        </div>
    </Index>
</template>

<style scoped>
.person-avatar-image,
.person-avatar-placeholder {
    align-items: center;
    border-radius: 10px;
    display: flex;
    flex: 0 0 84px;
    height: 84px;
    justify-content: center;
    overflow: hidden;
    width: 84px;
}

.person-avatar-image img {
    height: 100%;
    object-fit: cover;
    width: 100%;
}

.person-avatar-placeholder {
    font-size: 2rem;
    font-weight: 700;
    text-transform: uppercase;
}

.action-panel,
.metric-box,
.membership-card {
    background: var(--bs-body-bg);
    border: 1px solid var(--bs-border-color);
    border-radius: 10px;
}

.action-panel {
    min-width: 260px;
    padding: 1rem;
}

.membership-card {
    padding: 1rem;
}

.metric-box {
    padding: .875rem 1rem;
    height: 100%;
}

.empty-state {
    align-items: center;
    background: var(--bs-body-bg);
    border: 1px dashed var(--bs-border-color);
    border-radius: 10px;
    color: var(--bs-secondary-color);
    display: flex;
    justify-content: center;
    min-height: 120px;
    padding: 1rem;
    text-align: center;
}
</style>
