<script setup>
import Pagination from '@/Components/Pagination.vue';
import { computed } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import Index from '@/Layouts/Index.vue';
import { useTrans } from '/resources/js/trans';
import { useAuth } from '@/composables/useAuth';
defineProps({ services: Object });
const page = usePage();
const locale = computed(() => page.props.locale ?? page.props.lang ?? 'hy');
const t = key => useTrans('app.visitor_services.' + key);
const { hasAnyRole } = useAuth();
const canEditCatalog = computed(() => page.props.visitorServiceCapabilities?.manage ?? hasAnyRole(['super_admin', 'sales_manager']));
const money = value => Number(value ?? 0).toLocaleString(locale.value === 'hy' ? 'hy-AM' : locale.value === 'ru' ? 'ru-RU' : 'en-US');
</script>

<template>
    <Head :title="t('title')" />
    <Index>
        <template #header><h2 class="mb-0">{{ t('title') }}</h2></template>
        <div class="container-fluid py-4">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="mb-0">{{ t('catalog') }}</h5>
                    <Link v-if="canEditCatalog" :href="route('visitor-services.services.create', { locale })" class="btn btn-primary">{{ t('new_service') }}</Link>
                </div>
                <TableScroll>
                    <table class="table">
                        <thead><tr><th v-if="canEditCatalog">{{ t('actions') }}</th><th>{{ t('name') }}</th><th>{{ t('category') }}</th><th>{{ t('pricing_type') }}</th><th>{{ t('price') }}</th><th>{{ t('status') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="service in services.data" :key="service.id">
                                <td v-if="canEditCatalog"><Link :href="route('visitor-services.services.edit', { locale, service: service.id })" class="btn btn-sm btn-outline-primary">{{ t('edit') }}</Link></td>
                                <td>{{ service.name }}</td>
                                <td>{{ service.category?.name ?? '-' }}</td>
                                <td>{{ service.pricing_type === 'minute' ? t('per_minute') : service.pricing_type === 'visit' ? t('per_visit') : '-' }}</td>
                                <td>{{ money(service.price) }}</td>
                                <td>{{ service.active ? t('active') : t('inactive') }}</td>
                            </tr>
                            <tr v-if="!services.data.length"><td :colspan="canEditCatalog ? 6 : 5" class="text-center text-muted">{{ t('no_services') }}</td></tr>
                        </tbody>
                    </table>
                </TableScroll>
                    <div class="card-footer">
                        <Pagination :paginator="services" list="services" />
                    </div>
            </div>
        </div>
    </Index>
</template>
