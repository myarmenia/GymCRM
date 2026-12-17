<script setup>
import { computed, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import Index from '@/Layouts/Index.vue';
import Pagination from '@/Components/Pagination.vue';
import { printHdmReceipt } from '@/composables/useHdmPrint';
import { useTrans } from '/resources/js/trans';
import { useAuth } from '@/composables/useAuth';
import axios from 'axios';
const props = defineProps({ sales: Object, gateway: Object });
const page = usePage();
const locale = computed(() => page.props.locale ?? page.props.lang ?? 'hy');
const t = key => useTrans('app.visitor_services.' + key);
const { hasRole } = useAuth();
const canCancel = computed(() => page.props.visitorServiceCapabilities?.cancel ?? !hasRole('super_admin'));
const money = value => Number(value ?? 0).toLocaleString(locale.value === 'hy' ? 'hy-AM' : locale.value === 'ru' ? 'ru-RU' : 'en-US');
const date = value => value ? String(value).slice(0, 10) : '-';
const usedQuantity = sale => sale.pricing_type === 'minute'
    ? (Number(sale.visits_used) > 0 ? sale.duration_minutes : 0)
    : sale.visits_used;
const cancellingId = ref(null);
const message = ref('');
const cancelSale = async sale => {
    if (!canCancel.value || cancellingId.value || !window.confirm(t('cancel') + '?')) return;
    cancellingId.value = sale.id;
    message.value = '';
    try {
        const response = await axios.patch(route('visitor-services.sales.cancel', { locale: locale.value, sale: sale.id }));
        if (response.data.print_data) {
            const printed = await printHdmReceipt(response.data.print_data, props.gateway, locale.value);
            if (!printed.success) message.value = printed.message ?? t('return_failed');
        }
        router.reload({ only: ['sales'] });
    } catch (error) {
        message.value = error.response?.data?.errors?.cancel?.[0]
            ?? error.response?.data?.message ?? t('return_failed');
    } finally {
        cancellingId.value = null;
    }
};
</script>

<template>
    <Head :title="t('sales')" />
    <Index>
        <template #header><h2 class="mb-0">{{ t('sales') }}</h2></template>
        <div class="container-fluid py-4">
            <div v-if="message" class="alert alert-warning">{{ message }}</div>
            <div class="card">
                <div class="card-header"><h5 class="mb-0">{{ t('sales') }}</h5></div>
                <div class="table-responsive">
                    <table class="table">
                        <thead><tr><th>{{ t('visitor') }}</th><th>{{ t('name') }}</th><th>{{ t('quantity') }}</th><th>{{ t('price') }}</th><th>{{ t('starts_on') }}</th><th>{{ t('ends_on') }}</th><th>{{ t('used') }}</th><th>{{ t('status') }}</th><th v-if="canCancel">{{ t('actions') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="sale in sales.data" :key="sale.id">
                                <td>{{ sale.person?.name }} {{ sale.person?.surname }}</td>
                                <td>{{ sale.name }}</td>
                                <td>{{ sale.pricing_type === 'minute' ? `${sale.duration_minutes} ${t('minutes')}` : sale.pricing_type === 'visit' ? `${sale.visits_limit} ${t('visits')}` : '-' }}</td>
                                <td>{{ money(sale.price) }}</td>
                                <td>{{ date(sale.starts_on) }}</td><td>{{ date(sale.ends_on) }}</td>
                                <td>{{ usedQuantity(sale) }}</td>
                                <td>{{ sale.status === 'active' ? t('active') : sale.status === 'cancelled' ? t('cancelled') : sale.status === 'cancellation_pending' ? t('cancellation_pending') : sale.status }}</td>
                                <td v-if="canCancel"><button v-if="sale.status === 'active'" class="btn btn-sm btn-outline-danger" :disabled="cancellingId === sale.id" @click="cancelSale(sale)">{{ t('cancel') }}</button></td>
                            </tr>
                            <tr v-if="!sales.data?.length"><td :colspan="canCancel ? 9 : 8" class="text-center text-muted">{{ t('no_sales') }}</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="card-body"><Pagination v-if="sales.links?.length > 3" :links="sales.links" /></div>
            </div>
        </div>
    </Index>
</template>
