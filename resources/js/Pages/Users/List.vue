<script setup>
import { visitList } from '@/utils/listPagination';
import { translate } from '/resources/js/trans'
import { usePage as useTranslationPage } from '@inertiajs/vue3'
import { computed, ref, watch } from "vue";
import Index from "@/Layouts/Index.vue";
import { Head } from "@inertiajs/vue3";
import { Link, usePage } from "@inertiajs/vue3";
import { useTrans } from "/resources/js/trans";
import ToggleStatus from "@/Components/ToggleStatus.vue";
import DeleteButton from "@/Components/DeleteButton.vue";
import Pagination from "@/Components/Pagination.vue";
import { useAuth } from "@/composables/useAuth";
import TableFilter from "@/Components/TableFilter.vue";

const translationPage = useTranslationPage()
const t = (key, replacements = {}) => translate(translationPage.props.translations, `app.${key}`, replacements)

const props = defineProps({
    users: Object,
    staffCapabilities: Object,
    roles: {
        type: Array,
        default: () => [],
    },
    canViewGymColumn: {
        type: Boolean,
        default: false,
    },
});

const page = usePage();
const currentLocale = computed(() => page.props.lang ?? page.props.locale ?? "hy");

const usersList = ref(props.users.data);
const pagination = ref(props.users);
const { hasAnyRole } = useAuth();
const canManageUsers = computed(() =>
    hasAnyRole(["owner", "super_admin", "admin"]),
);
const canViewUsers = computed(() =>
    hasAnyRole(["owner", "admin", "super_admin", "sales_manager", "manager", "founder"]),
);
const canCreateStaff = computed(() => props.staffCapabilities?.create ?? canManageUsers.value);
const canAct = (user, action) => user.staffActions
    ? Boolean(user.staffActions[action])
    : (action === 'view' ? canViewUsers.value : canManageUsers.value);
const hasActions = (user) => ['view', 'update', 'status', 'delete'].some(action => canAct(user, action));
const filters = ref({
    date_field: "created_at",
    ...Object.fromEntries(new URLSearchParams(window.location.search)),
});
const userFilterSelectFields = computed(() => [
    {
        name: "role",
        label: "Role",
        placeholder: "All roles",
        options: props.roles,
    },
    
]);
const userFilterDateFields = [
    { value: "created_at", label: "Created at" },
];

watch(
    () => props.users,
    (users) => {
        usersList.value = users.data;
        pagination.value = users;
    },
);

const applyFilters = (payload) => {
    visitList(
        route("user.list", { locale: currentLocale.value }),
        payload,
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
        route("user.list", { locale: currentLocale.value }),
        {},
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        },
    );
};


</script>

<template>
    <Head :title="t('operations.user_list')" />

    <Index>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                {{ t('operations.user_list') }}
            </h2>
        </template>

        <TableFilter
            v-model="filters"
            name-mode="separate"
            :select-fields="userFilterSelectFields"
            :date-fields="userFilterDateFields"
            :show-date-field-selector="false"
            @filter="applyFilters"
            @reset="resetFilters"
        />

        <div class="card">
            <div
                class="card-header d-flex justify-content-between align-items-center"
            >
                <h5 class="mb-0">{{ t('operations.user_list') }}</h5>
                <Link
                    v-if="canCreateStaff"
                    class="btn create-new btn-primary"
                    tabindex="0"
                    aria-controls="DataTables_Table_0"
                    type="button"
                    :href="route('user.create', { locale: currentLocale })"
                >
                    <span>
                        <span class="d-flex align-items-center gap-2">
                            <i class="icon-base ti tabler-plus icon-sm"></i>
                            <span class="d-none d-sm-inline-block"
                                >{{ t('operations.add_new_employee') }}</span
                            >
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
                                <th>{{ t('action.action') }}</th>
                                <th>{{ t('auth.name') }}</th>
                                <th>{{ t('filter.surname') }}</th>
                                <th>{{ t('filter.phone') }}</th>
                                <th>{{ t('auth.email') }}</th>
                                <th>{{ t('staff_reports.roles') }}</th>
                                <th v-if="canViewGymColumn">{{ t('filter.gym') }}</th>
                                <th>{{ t('status.status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="user in usersList" :key="user.id">
                                <td>{{ user.id }}</td>
                                <td>
                                    <div v-if="hasActions(user)" class="dropdown">
                                        <button
                                            type="button"
                                            class="btn p-0 dropdown-toggle hide-arrow"
                                            data-bs-toggle="dropdown"
                                        >
                                            <i
                                                class="icon-base ti tabler-dots-vertical"
                                            ></i>
                                        </button>
                                        <div class="dropdown-menu">
                                            <a
                                                v-if="canAct(user, 'status')"
                                                class="dropdown-item waves-effect"
                                                href="javascript:void(0);"
                                            >
                                                <ToggleStatus
                                                    :model="'users'"
                                                    :model-id="user.id"
                                                    :active="user.active"
                                                    :prefix="'tables'"
                                                    :label="
                                                        useTrans(
                                                            'app.status.status',
                                                        )
                                                    "
                                                    @update="
                                                        user.active = $event
                                                    "
                                                />
                                            </a>
                                            <Link
                                                v-if="canAct(user, 'update')"
                                                class="dropdown-item waves-effect"
                                                :href="
                                                    route('user.edit', {
                                                        locale: currentLocale,
                                                        id: user.id,
                                                    })
                                                "
                                            >
                                                <i
                                                    class="icon-base ti tabler-pencil me-1"
                                                ></i>
                                                {{ t('action.edit') }}
                                            </Link>
                                            <Link
                                                v-if="canAct(user, 'view')"
                                                class="dropdown-item waves-effect"
                                                :href="route('user.show', { locale: currentLocale, id: user.id })"
                                            >
                                                <i
                                                    class="icon-base ti tabler-eye me-1"
                                                ></i>
                                                {{ t('staff_reports.view') }}
                                            </Link>
                                           
                                            <a
                                                v-if="canAct(user, 'delete')"
                                                class="dropdown-item waves-effect"
                                                href="javascript:void(0);"
                                            >
                                                <DeleteButton
                                                    :model="'users'"
                                                    :prefix="'tables'"
                                                    :model-id="user.id"
                                                    @deleted="
                                                        usersList =
                                                            usersList.filter(
                                                                (u) =>
                                                                    u.id !==
                                                                    $event,
                                                            )
                                                    "
                                                />
                                            </a>
                                        </div>
                                    </div>
                                </td>
                                <td>{{ user.name }}</td>
                                <td>{{ user.surname }}</td>
                                <td>{{ user.phone }}</td>
                                <td>{{ user.email }}</td>
                                <td>
                                    <span
                                        v-for="role in user.roles"
                                        :key="role.name"
                                        class="badge bg-label-primary"
                                    >
                                        {{useTrans(`page.roles.${role.name}`) }}
                                    </span>
                                </td>

                                <td v-if="canViewGymColumn">
                                    {{ user.gym?.name ?? '—' }}
                                </td>
                                <td>
                                    <span
                                        class="badge me-1"
                                        :class="
                                            user.active
                                                ? 'bg-label-success'
                                                : 'bg-label-danger'
                                        "
                                    >
                                        {{
                                            user.active
                                                ? useTrans("app.status.active")
                                                : useTrans(
                                                      "app.status.inactive",
                                                  )
                                        }}
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </TableScroll>
            </div>

            <div class="card-footer">
                <Pagination :paginator="pagination" list="users" />
            </div>
        </div>
    </Index>
</template>
