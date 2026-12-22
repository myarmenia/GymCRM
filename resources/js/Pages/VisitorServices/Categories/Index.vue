<script setup>
import Pagination from '@/Components/Pagination.vue';
import { computed } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import Index from '@/Layouts/Index.vue';
import { useTrans } from '/resources/js/trans';
import { useAuth } from '@/composables/useAuth';
defineProps({ categories: Object });
const page = usePage();
const locale = computed(() => page.props.locale ?? page.props.lang ?? 'hy');
const t = key => useTrans('app.visitor_services.' + key);
const { hasAnyRole } = useAuth();
const canEditCatalog = computed(() => page.props.visitorServiceCapabilities?.manage ?? hasAnyRole(['super_admin', 'sales_manager']));
</script>

<template>
    <Head :title="t('categories_title')" />
    <Index>
        <template #header><h2 class="mb-0">{{ t('categories_title') }}</h2></template>
        <div class="container-fluid py-4">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="mb-0">{{ t('categories_title') }}</h5>
                    <Link v-if="canEditCatalog" :href="route('visitor-services.categories.create', { locale })" class="btn btn-primary">{{ t('new_category') }}</Link>
                </div>
                <TableScroll>
                    <table class="table">
                        <thead><tr><th v-if="canEditCatalog">{{ t('actions') }}</th><th>{{ t('category_name') }}</th><th>{{ t('services_count') }}</th><th>{{ t('status') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="category in categories.data" :key="category.id">
                                <td v-if="canEditCatalog"><Link :href="route('visitor-services.categories.edit', { locale, category: category.id })" class="btn btn-sm btn-outline-primary">{{ t('edit') }}</Link></td>
                                <td>{{ category.name }}</td>
                                <td>{{ category.services_count }}</td>
                                <td>{{ category.active ? t('active') : t('inactive') }}</td>
                            </tr>
                            <tr v-if="!categories.data.length"><td :colspan="canEditCatalog ? 4 : 3" class="text-center text-muted">{{ t('no_categories') }}</td></tr>
                        </tbody>
                    </table>
                </TableScroll>
                    <div class="card-footer">
                        <Pagination :paginator="categories" list="categories" />
                    </div>
            </div>
        </div>
    </Index>
</template>
