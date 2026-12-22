<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useTrans } from '@/trans';
import { formatDateTimeInYerevan } from '@/utils/yerevanDate';

const props = defineProps({
    sale: { type: Object, required: true },
    transaction: { type: Object, required: true },
});

const emit = defineEmits(['close']);
const page = usePage();
const canViewCustomer = computed(() => page.props.canViewMemberProfile ?? true);
const canViewSale = computed(() => page.props.membershipCapabilities == null
    || ['profile', 'pay', 'refund', 'cancel'].some(action => page.props.membershipCapabilities[action]));
const t = (key, fallback) => {
    const path = 'app.finance_sale.' + key;
    const value = useTrans(path);
    return value === path ? (fallback ?? '—') : value;
};
const status = value => value ? t('status.' + value, value) : '—';
const money = value => Number(value).toLocaleString('hy-AM', { maximumFractionDigits: 2 }) + ' ֏';
const discountValue = (type, value) => type === 'percent' ? Number(value) + '%' : money(value);

const pricing = computed(() => props.sale.main_pricing
    ? [
        { key: 'internal', label: t('internal_amounts'), values: props.sale.main_pricing },
        ...(props.sale.is_hdm ? [{ key: 'fiscal', label: t('fiscal_amounts'), values: props.sale.pricing }] : []),
    ]
    : [{ key: 'amount', label: t('amount'), values: props.sale.pricing }]);

const amountFields = ['original', 'manual_discount', 'membership_discount', 'final', 'paid', 'refunded', 'net_paid', 'remaining'];

const isCurrent = item => item.transaction_id === props.transaction.id;
const fiscalIdentifiers = receipt => [receipt.receipt_number, receipt.sequence_number].filter(Boolean).join(' / ');
</script>

<template>
    <section class="border rounded px-3 py-3 bg-body" :aria-label="t('sale') + ' #' + sale.id">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <strong>{{ t('sale') }} #{{ sale.id }}</strong>
                <Link
                    v-if="sale.customer_id && canViewCustomer"
                    :href="route('person.profile', { locale: page.props.locale, id: sale.customer_id })"
                    class="fw-semibold link-primary text-decoration-underline"
                >{{ sale.customer }}</Link>
                <span v-else>{{ sale.customer || '—' }}</span>
                <span>{{ sale.plan || '—' }}</span>
                <span class="badge bg-label-secondary">{{ status(sale.payment_status) }}</span>
                <span v-if="sale.deleted" class="badge bg-label-danger">{{ status('deleted') }}</span>
            </div>
            <Link
                v-if="!sale.deleted && canViewSale"
                :href="route('membership_sale.payments', { locale: page.props.locale, id: sale.id })"
                class="btn btn-sm btn-outline-primary"
            >{{ t('open_sale') }}</Link>
        </div>

        <dl class="row gx-4 gy-2 mb-3">
            <div class="col-auto"><dt>{{ t('seller') }}</dt><dd>{{ sale.seller || '—' }}</dd></div>
            <div v-if="sale.partner" class="col-auto"><dt>{{ t('partner') }}</dt><dd>{{ sale.partner }}</dd></div>
            <div class="col-auto"><dt>{{ t('fiscal_mode') }}</dt><dd>{{ t(sale.is_hdm ? 'with_fiscal_receipt' : 'without_fiscal_receipt') }}</dd></div>
        </dl>

        <div v-for="membership in sale.memberships" :key="membership.id" class="mb-2 d-flex flex-wrap gap-2 align-items-center">
            <strong>{{ t('membership') }} #{{ membership.id }}</strong>
            <span>{{ t('trainer') }} · {{ membership.trainer || '—' }}</span>
        </div>

        <div class="mt-3 border rounded sale-pricing">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">{{ t('sale_amounts') }}</th>
                        <th v-for="field in amountFields" :key="field" scope="col" class="text-end">
                            {{ t(field) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="group in pricing" :key="group.key">
                        <th scope="row" class="text-body">{{ group.label }}</th>
                        <td
                            v-for="field in amountFields"
                            :key="field"
                            class="text-end text-nowrap"
                            :class="{ 'fw-semibold': field === 'remaining' }"
                        >
                            {{ money(group.values[field]) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="sale.manual_discount_type && sale.manual_discount_value != null" class="mt-2">
            {{ t('manual_discount') }} · {{ discountValue(sale.manual_discount_type, sale.manual_discount_value) }}
        </div>
        <ul v-if="sale.discounts.length" class="list-unstyled mb-0 mt-2">
            <li v-for="discount in sale.discounts" :key="discount.id">
                {{ discount.name || t('membership_discount') }} · {{ money(discount.amount) }}
                <span v-if="discount.type === 'percent' && discount.value != null">({{ Number(discount.value) }}%)</span>
            </li>
        </ul>
        <div v-if="sale.notes" class="mt-2 text-break"><strong>{{ t('notes') }} </strong>{{ sale.notes }}</div>

        <h6 class="mt-3 mb-2">{{ t('history') }}</h6>
        <table class="table table-sm align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col">{{ t('operation') }}</th>
                    <th scope="col">{{ t('date') }}</th>
                    <th scope="col">{{ t('amount') }}</th>
                    <th scope="col">{{ t('method') }}</th>
                    <th scope="col">{{ t('state') }}</th>
                    <th scope="col">{{ t('receipt') }}</th>
                    <th scope="col">{{ t('recorded_by') }}</th>
                    <th scope="col">{{ t('notes') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="item in sale.history" :key="item.key" :class="{ 'table-primary': isCurrent(item) }">
                    <td>
                        <strong>{{ t(item.type) }}</strong>
                        <span v-if="isCurrent(item)" class="badge bg-primary ms-1">{{ t('current') }}</span>
                        <small class="d-block text-muted">
                            {{ t('payment_number') }} #{{ item.payment_id }}
                            <span v-if="item.transaction_id"> · {{ t('movement') }} #{{ item.transaction_id }}</span>
                        </small>
                        <small v-if="item.parent_payment_id" class="d-block text-muted">
                            {{ t('original_payment') }} #{{ item.parent_payment_id }}
                        </small>
                        <small v-if="item.reversal_of_id" class="d-block text-muted">
                            {{ t('corrected_movement') }} #{{ item.reversal_of_id }}
                        </small>
                    </td>
                    <td class="text-nowrap">{{ formatDateTimeInYerevan(item.occurred_at) }}</td>
                    <td class="text-nowrap">
                        <template v-if="sale.main_pricing && item.type !== 'correction'">
                            <div>{{ t('internal') }} · {{ money(item.main_amount ?? item.amount) }}</div>
                            <div v-if="item.is_hdm">{{ t('fiscal') }} · {{ money(item.amount) }}</div>
                        </template>
                        <template v-else>{{ money(item.amount) }}</template>
                    </td>
                    <td>{{ [item.payment_method, item.card_type].filter(Boolean).join(' · ') || '—' }}</td>
                    <td>
                        {{ status(item.status) }}
                        <div v-if="item.ledger_status === 'reversed'">{{ status('reversed') }}</div>
                        <div v-if="item.deleted">{{ status('deleted') }}</div>
                    </td>
                    <td>
                        <div v-for="receipt in item.receipts" :key="receipt.id" class="text-nowrap">
                            {{ t('receipt_type.' + receipt.type, receipt.type) }} · {{ status(receipt.status) }}
                            <small v-if="fiscalIdentifiers(receipt)" class="text-muted">{{ fiscalIdentifiers(receipt) }}</small>
                        </div>
                        <span v-if="!item.receipts.length">{{ item.is_hdm ? t('receipt_missing') : '—' }}</span>
                    </td>
                    <td>{{ item.recorded_by || '—' }}</td>
                    <td class="text-break">{{ item.notes || '—' }}</td>
                </tr>
            </tbody>
        </table>

        <div class="mt-3 d-flex justify-content-end">
            <button type="button" class="btn btn-sm btn-outline-secondary" @click="emit('close')">
                {{ t('close_details') }}
            </button>
        </div>
    </section>
</template>
