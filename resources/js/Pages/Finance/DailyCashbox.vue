<script setup>
import { computed } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import Index from '@/Layouts/Index.vue'
import Pagination from '@/Components/Pagination.vue'
import { translate } from '/resources/js/trans'

const props = defineProps({
    date: { type: String, required: true },
    summary: { type: Object, required: true },
    entries: { type: Object, required: true },
})

const page = usePage()
const locale = computed(() => page.props.locale ?? page.props.lang ?? 'hy')
const t = key => translate(page.props.translations, `app.daily_cashbox.${key}`)
const amount = value => Number(value || 0).toLocaleString(locale.value === 'hy' ? 'hy-AM' : locale.value, {
    maximumFractionDigits: 2,
})
const summaryCards = computed(() => [
    { label: 'received_total', value: props.summary.received_amount, money: true },
    { label: 'expense_total', value: props.summary.expense_amount, money: true },
    { label: 'net_total', value: props.summary.net_amount, money: true },
    { label: 'payments_count', value: props.summary.payments_count },
    { label: 'expenses_count', value: props.summary.expenses_count },
    { label: 'today_sales_count', value: props.summary.today_sales_count },
])
</script>

<template>
    <Head :title="t('title')" />
    <Index>
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-4">
            <div>
                <h2 class="mb-1">{{ t('title') }}</h2>
                <p class="text-muted mb-1">{{ t('description') }}</p>
                <span class="text-muted">{{ date }} · {{ t('timezone') }}</span>
            </div>
        </div>

        <div class="row g-3 mb-4">
            <div v-for="card in summaryCards" :key="card.label" class="col-12 col-sm-6 col-lg-4">
                <div class="card h-100"><div class="card-body">
                    <div class="text-muted mb-2">{{ t(card.label) }}</div>
                    <h3 class="mb-0">{{ amount(card.value) }}{{ card.money ? ' ֏' : '' }}</h3>
                </div></div>
            </div>
        </div>

        <div v-if="summary.payment_methods.length" class="row g-3 mb-4">
            <div v-for="method in summary.payment_methods" :key="method.id" class="col-12 col-sm-6 col-lg-3">
                <div class="card h-100"><div class="card-body">
                    <h6 class="mb-3">{{ method.name }}</h6>
                    <div class="d-flex justify-content-between gap-3 mb-1">
                        <span class="text-muted">{{ t('payment') }}</span>
                        <span class="text-nowrap">{{ amount(method.amount) }} ֏</span>
                    </div>
                    <div class="d-flex justify-content-between gap-3 mb-2">
                        <span class="text-muted">{{ t('expense') }}</span>
                        <span class="text-nowrap">{{ amount(method.expense_amount) }} ֏</span>
                    </div>
                    <div class="d-flex justify-content-between gap-3 border-top pt-2">
                        <strong>{{ t('net') }}</strong>
                        <strong class="text-nowrap">{{ amount(method.net_amount) }} ֏</strong>
                    </div>
                </div></div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h5 class="mb-0">{{ t('entries') }}</h5></div>
            <div class="table-responsive">
                <table class="table mb-0">
                    <thead><tr>
                        <th>{{ t('time') }}</th>
                        <th>{{ t('operation') }}</th>
                        <th>{{ t('customer') }}</th>
                        <th>{{ t('membership_or_details') }}</th>
                        <th>{{ t('sale') }}</th>
                        <th>{{ t('payment_method') }}</th>
                        <th class="text-end">{{ t('amount') }}</th>
                    </tr></thead>
                    <tbody>
                        <tr v-for="entry in entries.data" :key="entry.id">
                            <td class="text-nowrap">{{ entry.occurred_at.slice(11, 16) }}</td>
                            <td><span class="badge" :class="entry.direction === 'expense' ? 'bg-label-danger' : 'bg-label-success'">
                                {{ t(entry.kind) }}
                            </span></td>
                            <td>{{ entry.customer }}</td>
                            <td>
                                {{ entry.membership }}
                                <div v-if="entry.description" class="text-muted small text-break">{{ entry.description }}</div>
                            </td>
                            <td><span v-if="entry.previous_sale !== null" class="badge" :class="entry.previous_sale ? 'bg-label-secondary' : 'bg-label-primary'">
                                {{ t(entry.previous_sale ? 'previous_sale' : 'today_sale') }}
                            </span><span v-else>-</span></td>
                            <td>
                                {{ entry.payment_method }}
                                <span v-if="entry.card_type" class="text-muted"> · {{ entry.card_type }}</span>
                            </td>
                            <td class="text-end text-nowrap fw-semibold" :class="{ 'text-danger': entry.direction === 'expense' }">
                                {{ entry.direction === 'expense' ? '−' : '' }}{{ amount(entry.amount) }} ֏
                            </td>
                        </tr>
                        <tr v-if="!entries.data.length">
                            <td colspan="7" class="text-center text-muted py-5">{{ t('empty') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="entries.last_page > 1" class="card-body pt-0">
                <Pagination :links="entries.links" />
            </div>
        </div>
    </Index>
</template>
