<script setup>
import { Head } from '@inertiajs/vue3';
import Index from '@/Layouts/Index.vue';
import CategoryForm from '../CategoryForm.vue';
import { useTrans } from '/resources/js/trans';
const t = key => useTrans('app.visitor_services.' + key);
</script>
<template>
    <Head :title="t('new_category')" />
    <Index>
        <template #header><h2 class="mb-0">{{ t('new_category') }}</h2></template>
        <div class="container-fluid py-4"><CategoryForm /></div>
    </Index>
</template>
