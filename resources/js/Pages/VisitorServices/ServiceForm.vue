<script setup>
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useTrans } from '/resources/js/trans';

const props = defineProps({ service: { type: Object, default: null }, categories: Array });
const page = usePage();
const locale = computed(() => page.props.locale ?? page.props.lang ?? 'hy');
const t = key => useTrans('app.visitor_services.' + key);
const form = useForm({
    visitor_service_category_id: props.service?.visitor_service_category_id ?? '',
    name: props.service?.name ?? '',
    price: props.service?.price ?? 0,
    adg_code: props.service?.adg_code ?? '',
    use_duration: props.service?.duration_minutes != null,
    duration_minutes: props.service?.duration_minutes ?? 5,
    use_visits: props.service?.visits_limit != null,
    visits_limit: props.service?.visits_limit ?? 1,
    active: props.service?.active ?? true,
});
const save = () => {
    if (props.service) {
        form.put(route('visitor-services.services.update', { locale: locale.value, service: props.service.id }));
    } else {
        form.post(route('visitor-services.services.store', { locale: locale.value }));
    }
};
</script>

<template>
    <form class="card" @submit.prevent="save">
        <div class="card-body">
            <div v-if="!categories.length" class="alert alert-warning">
                {{ t('create_category_first') }}
                <Link :href="route('visitor-services.categories.create', { locale })">{{ t('new_category') }}</Link>
            </div>
            <label class="form-label">{{ t('category') }}</label>
            <select v-model="form.visitor_service_category_id" class="form-select" required>
                <option value="">{{ t('select') }}</option>
                <option v-for="category in categories" :key="category.id" :value="category.id">{{ category.name }}</option>
            </select>
            <div class="text-danger small mb-3">{{ form.errors.visitor_service_category_id }}</div>

            <label class="form-label">{{ t('name') }}</label>
            <input v-model="form.name" class="form-control" required maxlength="255">
            <div class="text-danger small mb-3">{{ form.errors.name }}</div>

            <label class="form-label">{{ t('price') }}</label>
            <input v-model="form.price" type="number" min="0" step="0.01" class="form-control" required>
            <div class="text-danger small mb-3">{{ form.errors.price }}</div>

            <label class="form-label">{{ t('adg_code') }}</label>
            <input v-model="form.adg_code" class="form-control" maxlength="64">
            <div class="text-danger small mb-3">{{ form.errors.adg_code }}</div>

            <label class="form-check mb-2">
                <input v-model="form.use_duration" type="checkbox" class="form-check-input">
                <span class="form-check-label">{{ t('duration') }}</span>
            </label>
            <div v-if="form.use_duration" class="mb-3">
                <label class="form-label">{{ t('minutes') }}</label>
                <input v-model="form.duration_minutes" type="number" min="1" max="1440" class="form-control" required>
                <div class="text-danger small">{{ form.errors.duration_minutes }}</div>
            </div>
            <label class="form-check mb-2">
                <input v-model="form.use_visits" type="checkbox" class="form-check-input">
                <span class="form-check-label">{{ t('visits') }}</span>
            </label>
            <div v-if="form.use_visits" class="mb-3">
                <label class="form-label">{{ t('visits_limit') }}</label>
                <input v-model="form.visits_limit" type="number" min="1" class="form-control" required>
                <div class="text-danger small">{{ form.errors.visits_limit }}</div>
            </div>
            <label class="form-check mb-3">
                <input v-model="form.active" type="checkbox" class="form-check-input">
                <span class="form-check-label">{{ t('active') }}</span>
            </label>
            <button class="btn btn-primary" :disabled="form.processing || !categories.length">{{ t('save') }}</button>
            <Link :href="route('visitor-services.index', { locale })" class="btn btn-outline-secondary ms-2">{{ t('back') }}</Link>
        </div>
    </form>
</template>
