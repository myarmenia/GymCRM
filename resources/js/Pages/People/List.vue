<script setup>
import { useMembershipAccess } from '@/composables/useMembershipAccess'
import { visitList } from '@/utils/listPagination';
import { computed, nextTick, onMounted, ref, watch } from "vue";
import Index from "@/Layouts/Index.vue";
import { Head } from "@inertiajs/vue3";
import { Link, router, usePage } from "@inertiajs/vue3";
import DeleteButton from "@/Components/DeleteButton.vue";
import Pagination from "@/Components/Pagination.vue";
import TableFilter from "@/Components/TableFilter.vue";
import { useAuth } from "@/composables/useAuth";
import { useToast } from "vue-toastification";
import { translate } from '/resources/js/trans';
import { useConfirm } from '@/composables/useConfirm';

const props = defineProps({
    people: Object,
    memberCapabilities: { type: Object, default: null },
    section: { type: String, default: 'clients' },
    entryCodeType: String,
});

const page = usePage()
const membershipCan = useMembershipAccess();
const t = (key, replacements = {}) => translate(page.props.translations, `app.people.${key}`, replacements);
const contactNoteText = key => translate(page.props.translations, `app.contact_notes.${key}`);
const currentLocale = computed(() => page.props.lang ?? page.props.locale ?? "hy");
const { hasRole, hasAnyRole, roleNames } = useAuth();
const isSoleManager = computed(() => roleNames.value.length === 1 && roleNames.value[0] === 'manager');
const canManagePeople = computed(() =>
    props.memberCapabilities?.create ?? hasAnyRole(["sales_manager", "super_admin","manager","admin"]),
);
const canManagePeopleAction = computed(() =>
    hasAnyRole(["sales_manager", "super_admin","admin"]),
);
const canEditPeople = computed(() =>
    hasAnyRole(["manager", "sales_manager", "super_admin", "admin"]),
);
const canManagePersonVisits = computed(() =>
    hasAnyRole(["manager", "sales_manager", "super_admin","admin"]),
);
const canManualScan = computed(() =>
    (props.memberCapabilities?.visits ?? hasRole("manager")) &&
    Boolean(page.props.auth?.user?.gym_id) &&
    props.entryCodeType === "rfId",
);

const canSalesPersonVisits = computed(() =>
    hasAnyRole(["sales_manager"]),
);

const canSalesPersonVisitsForManager = computed(() =>
    hasAnyRole(["manager", "sales_manager"]),
);
const toast = useToast();
const { confirm } = useConfirm();
const manualScanCode = ref("");
const manualScanInput = ref(null);
const manualScanProcessing = ref(false);
const blockingPersonId = ref(null);

const peopleList = ref(props.people.data);
const pagination = ref(props.people);
const filters = ref({
    date_field: "created_at",
    ...Object.fromEntries([...new URLSearchParams(window.location.search)]
        .filter(([key]) => !['type', 'section', 'page'].includes(key))),
});
const sectionHref = section => route('person.list', {
    locale: currentLocale.value,
    ...Object.fromEntries(Object.entries(filters.value).filter(([key, value]) =>
        value !== '' && (section === 'clients' || key !== 'membership_alert'))),
    section,
});
const peopleFilterTextFields = computed(() => [
    { name: "name", label: t('name'), col: "col-md-3" },
    { name: "surname", label: t('surname'), col: "col-md-3" },
    { name: "phone", label: t('phone'), col: "col-md-3" },
    { name: "email", label: t('email'), type: "email", col: "col-md-3" },
    { name: "entry_code", label: t('entry_code'), col: "col-md-3" },
]);
const peopleFilterSelectFields = computed(() => [
    {
        name: "has_membership",
        label: t('membership'),
        placeholder: t('all'),
        options: [
            { value: "with", label: t('with_membership') },
            { value: "without", label: t('without_membership') },
        ],
    },
    ...(props.section === 'clients' ? [{
        name: "membership_alert",
        label: t('membership_alert'),
        placeholder: t('all'),
        options: [
            { value: "expired", label: t('membership_expired_alert') },
            { value: "expiring", label: t('membership_expiring_alert') },
        ],
    }] : []),
]);
const peopleFilterDateFields = computed(() => [
    { value: "birth_date", label: t('birth_date') },
    { value: "created_at", label: t('created_at') },
]);
const canViewServices = computed(() => page.props.visitorServiceCapabilities?.view ?? true);
const canSellServices = computed(() => page.props.visitorServiceCapabilities?.sell ?? canSalesPersonVisitsForManager.value);
const personTypeLabel = type => ({
    visitor: t('visitor'),
    guest: t('guest'),
    newcomer: t('newcomer'),
}[type] ?? type ?? "-");

const personTypeClass = type => ({
    visitor: "bg-label-secondary",
    guest: "bg-label-info",
    newcomer: "bg-label-primary",
}[type] ?? "bg-label-secondary");
const planName = plan => {
    return plan?.translations?.find(item => item.locale === currentLocale.value)?.name
        ?? plan?.name
        ?? (plan?.id ? `#${plan.id}` : null);
};
const membershipStatusLabel = status => ({
    waiting: t('waiting'),
    active: t('active'),
    frozen: t('frozen'),
    trainer_frozen: translate(page.props.translations, 'app.trainer_freeze.membership_frozen'),
    expired: t('expired'),
    deleted: t('deleted'),
    cancelled: t('cancelled'),
}[status] ?? status ?? '-');
const membershipStatusClass = status => ({
    waiting: 'bg-label-info',
    active: 'bg-label-success',
    frozen: 'bg-label-warning',
    trainer_frozen: 'bg-label-info',
    expired: 'bg-label-secondary',
    deleted: 'bg-label-secondary',
    cancelled: 'bg-label-danger',
}[status] ?? 'bg-label-secondary');
const membershipStatusOrder = {
    active: 0,
    frozen: 1,
    trainer_frozen: 1,
    waiting: 2,
    expired: 3,
    cancelled: 4,
    deleted: 5,
};
const membershipItems = person => [...(person.memberships ?? [])].sort((left, right) => {
    const statusDifference = (membershipStatusOrder[left.status] ?? 99)
        - (membershipStatusOrder[right.status] ?? 99);

    return statusDifference || Number(right.id || 0) - Number(left.id || 0);
});

watch(
    () => props.people,
    (people) => {
        peopleList.value = people.data;
        pagination.value = people;
    },
);

const applyFilters = (payload) => {
    visitList(
        route("person.list", { locale: currentLocale.value }),
        { ...payload, section: props.section },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        },
    );
};

const resetFilters = () => {
    filters.value = {
        date_field: "created_at",
    };

    visitList(
        route("person.list", { locale: currentLocale.value }),
        { section: props.section },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        },
    );
};

const blockPerson = async (person) => {
    if (person.is_blocked || blockingPersonId.value !== null) {
        return;
    }

    const approved = await confirm(t('confirm_block_user'), {
        confirmText: t('block_user'),
        confirmClass: 'btn-danger',
    });

    if (!approved) {
        return;
    }

    blockingPersonId.value = person.id;

    router.patch(
        route('person.block', {
            locale: currentLocale.value,
            id: person.id,
        }),
        {},
        {
            preserveScroll: true,
            onSuccess: () => toast.success(t('block_success')),
            onError: () => toast.error(t('block_failed')),
            onFinish: () => {
                blockingPersonId.value = null;
            },
        },
    );
};

onMounted(async () => {
    if (!canManualScan.value) {
        return;
    }

    await nextTick();
    manualScanInput.value?.focus();
});

const submitManualScan = async () => {
    const token = manualScanCode.value.trim().split("#")[0];

    if (!token || manualScanProcessing.value) {
        return;
    }

    manualScanProcessing.value = true;

    try {
        await axios.post(route("person.manual-scan", { locale: currentLocale.value }), {
            direction: "enter",
            entry_code: `${token}#${Math.floor(Date.now() / 1000)}`,
            type: "rfId",
        });

        manualScanCode.value = "";
        await nextTick();
        manualScanInput.value?.focus();
    } catch (error) {
        toast.error(error?.response?.data?.message ?? t('scan_failed'));
    } finally {
        manualScanProcessing.value = false;
    }
};
</script>

<template>
    <Head :title="t('clients')" />

    <Index>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                {{ t('clients') }}
            </h2>
        </template>

        <TableFilter
            v-model="filters"
            name-mode="separate"
            :text-fields="peopleFilterTextFields"
            :select-fields="peopleFilterSelectFields"
            :date-fields="peopleFilterDateFields"
            @filter="applyFilters"
            @reset="resetFilters"
        />

        <ul class="nav nav-tabs mb-4" role="tablist">
            <li class="nav-item" role="presentation">
                <Link class="nav-link" :class="{ active: section === 'clients' }"
                    :href="sectionHref('clients')" :aria-current="section === 'clients' ? 'page' : undefined">
                    {{ t('visitors_and_guests') }}
                </Link>
            </li>
            <li class="nav-item" role="presentation">
                <Link class="nav-link" :class="{ active: section === 'newcomers' }"
                    :href="sectionHref('newcomers')" :aria-current="section === 'newcomers' ? 'page' : undefined">
                    {{ t('newcomers') }}
                </Link>
            </li>
        </ul>

        <div class="card">
            <div
                class="card-header d-flex justify-content-between align-items-center"
            >
                <div class="d-flex align-items-center gap-2 flex-wrap">
                <h5 class="mb-0">{{ t(section === 'newcomers' ? 'newcomers' : 'visitors_and_guests') }}</h5>
                    <form
                        v-if="canManualScan"
                        class="d-flex align-items-center gap-2"
                        @submit.prevent="submitManualScan"
                    >
                        <input
                            ref="manualScanInput"
                            v-model="manualScanCode"
                            type="text"
                            class="form-control form-control-sm manual-scan-input"
                            :placeholder="t('scan_entry_code')"
                            :disabled="manualScanProcessing"
                            autocomplete="off"
                            autofocus
                        >
                    </form>
                </div>
                <Link
                    v-if="canManagePeople"
                    class="btn create-new btn-primary"
                    tabindex="0"
                    aria-controls="DataTables_Table_0"
                    type="button"
                    :href="route('person.create', { locale: currentLocale })"
                >
                    <span>
                        <span class="d-flex align-items-center gap-2">
                            <i class="icon-base ti tabler-plus icon-sm"></i>
                            <span class="d-none d-sm-inline-block">
                                {{ t('add_person') }}
                            </span>
                        </span>
                    </span>
                </Link>
            </div>
            <div class="card-body">
                <TableScroll class="text-nowrap">
                    <table class="table table-bordered">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>{{ t('actions') }}</th>
                                <th>{{ t('name') }}</th>
                                <th>{{ t('surname') }}</th>
                                <th>{{ t('email') }}</th>
                                <th>{{ t('phone') }}</th>
                                <th>{{ contactNoteText('latest_note') }}</th>
                                <th>{{ t('birth_date') }}</th>
                                <th>{{ t('type') }}</th>
                                <th>{{ t('membership') }}</th>
                                <th v-if="section === 'clients' && canViewServices">{{ t('active_visitor_services') }}</th>
                                <th v-if="hasRole('owner')">
                                    {{ t('gyms') }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="person in peopleList" :key="person.id" :class="{
                                'membership-alert-expired': person.membership_alert === 'expired',
                                'membership-alert-expiring': person.membership_alert === 'expiring',
                            }">
                                <td>{{ person.id }}</td>
                                <td>
                                    <div class="dropdown">
                                        <button
                                            type="button"
                                            class="btn p-0 dropdown-toggle hide-arrow"
                                            data-bs-toggle="dropdown"
                                        >
                                            <i class="icon-base ti tabler-dots-vertical"></i>
                                        </button>
                                        <div class="dropdown-menu">
                                            <Link
                                                v-if="person.memberActions?.profile ?? true"
                                                class="dropdown-item waves-effect"
                                                :href="
                                                    route('person.profile', {
                                                        locale: currentLocale,
                                                        id: person.id,
                                                    })
                                                "
                                            >
                                                <i class="icon-base ti tabler-eye me-1"></i>
                                                {{ t('view_profile') }}
                                            </Link>
                                            <Link
                                                v-if="membershipCan('sell', canSalesPersonVisitsForManager) && (section !== 'newcomers' || !isSoleManager)"
                                                class="dropdown-item waves-effect"
                                                :href="
                                                    route('membership_sale.create', {
                                                        locale: currentLocale,
                                                        person: person.id,
                                                    })
                                                "
                                            >
                                                <i class="icon-base ti tabler-credit-card-pay me-1"></i>
                                                {{ t('sell_membership') }}
                                            </Link>
                                            <Link
                                                v-if="canSellServices && section === 'clients' && person.type !== 'guest'"
                                                class="dropdown-item waves-effect"
                                                :href="route('visitor-services.sales.create', {
                                                    locale: currentLocale,
                                                    person: person.id,
                                                })"
                                            >
                                                <i class="icon-base ti tabler-clock-dollar me-1"></i>
                                                {{ translate(page.props.translations, 'app.visitor_services.sell') }}
                                            </Link>
                                            <Link
                                                v-if="membershipCan('sell', canSalesPersonVisitsForManager) && section === 'newcomers'"
                                                class="dropdown-item waves-effect"
                                                :href="
                                                    route('membership_sale.create', {
                                                        locale: currentLocale,
                                                        person: person.id,
                                                        single_visit: 1,
                                                    })
                                                "
                                            >
                                                <i class="icon-base ti tabler-ticket me-1"></i>
                                                {{ contactNoteText('single_visit_sale') }}
                                            </Link>
                                            <Link
                                                v-if="person.memberActions?.visits ?? canManagePersonVisits"
                                                class="dropdown-item waves-effect"
                                                :href="
                                                    route('person.visits', {
                                                        locale: currentLocale,
                                                        id: person.id,
                                                    })
                                                "
                                            >
                                                <i class="icon-base ti tabler-walk me-1"></i>
                                                {{ t('visits_management') }}
                                            </Link>
                                            <Link
                                                v-if="person.memberActions?.update ?? canEditPeople"
                                                class="dropdown-item waves-effect"
                                                :href="
                                                    route('person.edit', {
                                                        locale: currentLocale,
                                                        id: person.id,
                                                    })
                                                "
                                            >
                                                <i class="icon-base ti tabler-pencil me-1"></i>
                                                {{ t('edit') }}
                                            </Link>
                                            <button
                                                v-if="(person.memberActions?.block ?? canManagePeopleAction) && !person.is_blocked"
                                                type="button"
                                                class="dropdown-item waves-effect text-danger"
                                                :disabled="blockingPersonId === person.id"
                                                @click="blockPerson(person)"
                                            >
                                                <i class="icon-base ti tabler-ban me-1"></i>
                                                {{ t('block_user') }}
                                            </button>
                                            <a
                                                v-if="person.memberActions?.delete ?? canManagePeopleAction"
                                                class="dropdown-item waves-effect"
                                                href="javascript:void(0);"
                                            >
                                                <DeleteButton
                                                    :model="'people'"
                                                    :prefix="'tables'"
                                                    :model-id="person.id"
                                                    @deleted="
                                                        peopleList =
                                                            peopleList.filter(
                                                                (p) =>
                                                                    p.id !==
                                                                    $event,
                                                            )
                                                    "
                                                />
                                            </a>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    {{ person.name || '-' }}
                                    <span
                                        v-if="person.is_blocked"
                                        class="badge bg-label-danger ms-2"
                                    >
                                        {{ t('blocked') }}
                                    </span>
                                </td>
                                <td>{{ person.surname || '-' }}</td>
                                <td>{{ person.email || '-' }}</td>
                                <td>{{ person.phone || '-' }}</td>
                                <td class="text-break" style="min-width: 220px; max-width: 360px; white-space: pre-wrap">{{ person.latest_contact_note || '-' }}</td>
                                <td>{{ person.birth_date || '-' }}</td>
                                <td>
                                    <span
                                        class="badge"
                                        :class="personTypeClass(person.type)"
                                    >
                                        {{ personTypeLabel(person.type) }}
                                    </span>
                                </td>
                                <td>
                                    <div
                                        v-if="membershipItems(person).length"
                                        class="membership-list"
                                    >
                                        <div
                                            v-for="membership in membershipItems(person)"
                                            :key="membership.id"
                                            class="membership-list-item"
                                        >
                                            <span>{{ planName(membership.membership_plan) || '-' }}</span>
                                            <span
                                                class="badge"
                                                :class="membershipStatusClass(membership.status)"
                                            >
                                                {{ membershipStatusLabel(membership.status) }}
                                            </span>
                                        </div>
                                    </div>
                                    <span v-else>{{ t('no') }}</span>
                                </td>
                                <td v-if="section === 'clients' && canViewServices" style="min-width: 180px; white-space: normal">
                                    <div v-if="person.active_visitor_services?.length" class="d-flex flex-wrap gap-1">
                                        <span v-for="service in person.active_visitor_services" :key="service.id" class="badge bg-label-primary">
                                            {{ service.name }}
                                        </span>
                                    </div>
                                    <span v-else>-</span>
                                </td>
                                <td v-if="hasRole('owner')">
                                    <span v-if="person.gyms && person.gyms.length">
                                        {{ person.gyms.map(g => g.name).join(', ') }}
                                    </span>
                                    <span v-else>-</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </TableScroll>
            </div>

            <div class="card-footer">
                <Pagination :paginator="pagination" list="people" />
            </div>
        </div>
    </Index>
</template>

<style scoped>
.membership-alert-expired > td {
    background-color: rgba(234, 84, 85, 0.14) !important;
}

.membership-alert-expiring > td {
    background-color: rgba(255, 159, 67, 0.17) !important;
}

.manual-scan-input {
    min-width: 260px;
}

.membership-list {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 0.35rem;
}

.membership-list-item {
    display: flex;
    align-items: center;
    gap: 0.5rem;
}

@media (max-width: 575.98px) {
    .manual-scan-input {
        min-width: 200px;
    }
}
</style>
