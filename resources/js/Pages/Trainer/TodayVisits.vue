<script setup>
import { listSizes } from '@/utils/listPagination';
import { computed } from 'vue'
import { Head, Link, usePage } from '@inertiajs/vue3'
import { translate } from '/resources/js/trans'
import Index from '@/Layouts/Index.vue'
import Pagination from '@/Components/Pagination.vue'

const props = defineProps({
    canVisit: { type: Object, required: true },
    alreadyVisited: { type: Object, required: true },
    activeView: { type: String, default: 'can' },
})

const page = usePage()
const t = (key) => translate(page.props.translations, `app.${key}`)
const currentLocale = computed(() => page.props.locale ?? page.props.lang ?? 'hy')
const sections = computed(() => [
    {
        key: 'can',
        prop: 'canVisit',
        title: t('staff_reports.can_visit_today'),
        empty: t('staff_reports.no_customers_can_visit_today'),
        customers: props.canVisit,
    },
    {
        key: 'visited',
        prop: 'alreadyVisited',
        title: t('staff_reports.already_visited_today'),
        empty: t('staff_reports.no_customers_visited_today'),
        customers: props.alreadyVisited,
    },
])
const currentSection = computed(() => sections.value.find((section) => section.key === props.activeView) ?? sections.value[0])

const planName = (membership) => {
    const translations = membership.membership_plan?.translations ?? []
    return translations.find((item) => item.locale === currentLocale.value)?.name
        ?? membership.membership_plan?.name
        ?? '-'
}

const visitTime = (customer) => {
    const firstEntry = customer.memberships
        ?.map((membership) => membership.first_entry_at)
        .filter(Boolean)
        .sort()[0]

    return firstEntry ? firstEntry.slice(11, 16) : '-'
}
</script>

<template>
    <Head :title="t('sidebar.today_visits')" />

    <Index>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                {{ t('sidebar.today_visits') }}
            </h2>
        </template>

        <div class="card">
            <div class="card-header d-flex flex-wrap gap-2">
                <Link
                    v-for="section in sections"
                    :key="section.key"
                    :href="route('trainer.today-visits', { locale: currentLocale, ...listSizes(page.url.split('?')[1] ?? ''), ...(section.key === 'visited' ? { view: 'visited' } : {}) })"
                    class="btn"
                    :class="section.key === activeView ? 'btn-primary' : 'btn-outline-primary'"
                    :aria-current="section.key === activeView ? 'page' : undefined"
                >
                    {{ section.title }} ({{ section.customers.total }})
                </Link>
            </div>

            <div class="card-body">
                <div v-if="!currentSection.customers.data?.length" class="alert alert-info mb-0">
                    {{ currentSection.empty }}
                </div>

                <div v-else class="table-responsive">
                    <table class="table table-bordered align-middle mb-0">
                        <thead>
                            <tr>
                                <th>{{ t('sales.client') }}</th>
                                <th>{{ t('filter.phone') }}</th>
                                <th>{{ t('auth.email') }}</th>
                                <th>{{ t('staff_reports.membership_s') }}</th>
                                <th v-if="activeView === 'visited'">{{ t('staff_reports.visit_time') }}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="customer in currentSection.customers.data" :key="customer.id">
                                <td>{{ customer.name || '-' }} {{ customer.surname || '' }}</td>
                                <td>{{ customer.phone || '-' }}</td>
                                <td>{{ customer.email || '-' }}</td>
                                <td>
                                    <div v-for="membership in customer.memberships" :key="membership.id">
                                        {{ planName(membership) }}
                                        <span v-if="membership.status === 'waiting'" class="badge bg-label-warning ms-2">
                                            {{ t('status.pending') }}
                                        </span>
                                    </div>
                                </td>
                                <td v-if="activeView === 'visited'" class="text-nowrap">
                                    {{ visitTime(customer) }}
                                </td>
                                <td class="text-center">
                                    <Link
                                        :href="route('trainer.my-customers.show', { locale: currentLocale, personId: customer.id })"
                                        class="btn btn-sm btn-outline-primary"
                                        :title="t('sidebar.my_customers')"
                                    >
                                        <i class="icon-base ti tabler-eye"></i>
                                    </Link>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card-footer">
                <Pagination :paginator="currentSection.customers" :list="currentSection.prop" />
            </div>
        </div>
    </Index>
</template>
