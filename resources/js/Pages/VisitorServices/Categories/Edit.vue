<script setup>
import { Head } from '@inertiajs/vue3';
import Index from '@/Layouts/Index.vue';
import CategoryForm from '../CategoryForm.vue';
import { useTrans } from '/resources/js/trans';
defineProps({ category: Object });
const t = key => useTrans('app.visitor_services.' + key);
</script>
<template>
    <Head :title="t('edit_category')" />
    <Index>
        <template #header><h2 class="mb-0">{{ t('edit_category') }}</h2></template>
        <div class="container-fluid py-4"><CategoryForm :category="category" /></div>
    </Index>
</template>
