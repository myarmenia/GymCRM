<script setup>
import { computed } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import Index from '@/Layouts/Index.vue';
import Pagination from '@/Components/Pagination.vue';
import { useTrans } from '/resources/js/trans';
import { useAuth } from '@/composables/useAuth';
defineProps({ sales: Object });
const page = usePage();
const locale = computed(() => page.props.locale ?? page.props.lang ?? 'hy');
const t = key => useTrans('app.visitor_services.' + key);
const { hasRole } = useAuth();
const money = value => Number(value ?? 0).toLocaleString(locale.value === 'hy' ? 'hy-AM' : locale.value === 'ru' ? 'ru-RU' : 'en-US');
const date = value => value ? String(value).slice(0, 10) : '-';
const cancelSale = sale => {
    if (window.confirm(t('cancel') + '?')) {
        router.patch(route('visitor-services.sales.cancel', { locale: locale.value, sale: sale.id }));
    }
};
</script>

<template>
    <Head :title="t('sales')" />
    <Index>
        <template #header><h2 class="mb-0">{{ t('sales') }}</h2></template>
        <div class="container-fluid py-4">
            <div class="card">
                <div class="card-header"><h5 class="mb-0">{{ t('sales') }}</h5></div>
                <div class="table-responsive">
                    <table class="table">
                        <thead><tr><th>{{ t('visitor') }}</th><th>{{ t('name') }}</th><th>{{ t('price') }}</th><th>{{ t('starts_on') }}</th><th>{{ t('ends_on') }}</th><th>{{ t('used') }}</th><th>{{ t('status') }}</th><th v-if="!hasRole('super_admin')">{{ t('actions') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="sale in sales.data" :key="sale.id">
                                <td>{{ sale.person?.name }} {{ sale.person?.surname }}</td>
                                <td>{{ sale.name }}</td><td>{{ money(sale.price) }}</td>
                                <td>{{ date(sale.starts_on) }}</td><td>{{ date(sale.ends_on) }}</td>
                                <td>{{ sale.visits_used }} / {{ sale.visits_limit ?? '-' }}</td>
                                <td>{{ sale.status === 'active' ? t('active') : sale.status === 'cancelled' ? t('cancelled') : sale.status }}</td>
                                <td v-if="!hasRole('super_admin')"><button v-if="sale.status === 'active'" class="btn btn-sm btn-outline-danger" @click="cancelSale(sale)">{{ t('cancel') }}</button></td>
                            </tr>
                            <tr v-if="!sales.data?.length"><td :colspan="hasRole('super_admin') ? 7 : 8" class="text-center text-muted">{{ t('no_sales') }}</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="card-body"><Pagination v-if="sales.links?.length > 3" :links="sales.links" /></div>
            </div>
        </div>
    </Index>
</template>
