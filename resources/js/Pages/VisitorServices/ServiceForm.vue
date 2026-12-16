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
    pricing_type: props.service
        ? (props.service.pricing_type ?? (props.service.duration_minutes != null ? 'minute' : 'visit'))
        : '',
    adg_code: props.service?.adg_code ?? '',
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

            <label class="form-label">{{ t('pricing_type') }}</label>
            <select v-model="form.pricing_type" class="form-select mb-3" required>
                <option value="" disabled>{{ t('select') }}</option>
                <option value="minute">{{ t('per_minute') }}</option>
                <option value="visit">{{ t('per_visit') }}</option>
            </select>
            <div class="text-danger small mb-3">{{ form.errors.pricing_type }}</div>

            <label class="form-label">{{ form.pricing_type === 'minute' ? t('price_per_minute') : form.pricing_type === 'visit' ? t('price_per_visit') : t('price') }}</label>
            <input v-model="form.price" type="number" min="0" step="0.01" class="form-control" required>
            <div class="text-danger small mb-3">{{ form.errors.price }}</div>

            <label class="form-label">{{ t('adg_code') }}</label>
            <input v-model="form.adg_code" class="form-control" maxlength="64">
            <div class="text-danger small mb-3">{{ form.errors.adg_code }}</div>

            <label class="form-check mb-3">
                <input v-model="form.active" type="checkbox" class="form-check-input">
                <span class="form-check-label">{{ t('active') }}</span>
            </label>
            <button class="btn btn-primary" :disabled="form.processing || !categories.length">{{ t('save') }}</button>
            <Link :href="route('visitor-services.index', { locale })" class="btn btn-outline-secondary ms-2">{{ t('back') }}</Link>
        </div>
    </form>
</template>
