<script setup>
import { Head } from '@inertiajs/vue3';
import Index from '@/Layouts/Index.vue';
import ServiceForm from '../ServiceForm.vue';
import { useTrans } from '/resources/js/trans';
defineProps({ categories: Array });
const t = key => useTrans('app.visitor_services.' + key);
</script>
<template>
    <Head :title="t('new_service')" />
    <Index>
        <template #header><h2 class="mb-0">{{ t('new_service') }}</h2></template>
        <div class="container-fluid py-4"><ServiceForm :categories="categories" /></div>
    </Index>
</template>
