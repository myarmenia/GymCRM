<script setup>
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useTrans } from '/resources/js/trans';

const props = defineProps({ category: { type: Object, default: null } });
const page = usePage();
const locale = computed(() => page.props.locale ?? page.props.lang ?? 'hy');
const t = key => useTrans('app.visitor_services.' + key);
const form = useForm({ name: props.category?.name ?? '', active: props.category?.active ?? true });
const save = () => {
    if (props.category) {
        form.put(route('visitor-services.categories.update', { locale: locale.value, category: props.category.id }));
    } else {
        form.post(route('visitor-services.categories.store', { locale: locale.value }));
    }
};
</script>

<template>
    <form class="card" @submit.prevent="save">
        <div class="card-body">
            <label class="form-label">{{ t('category_name') }}</label>
            <input v-model="form.name" class="form-control" maxlength="255" required>
            <div class="text-danger small mb-3">{{ form.errors.name }}</div>
            <label class="form-check mb-3">
                <input v-model="form.active" type="checkbox" class="form-check-input">
                <span class="form-check-label">{{ t('active') }}</span>
            </label>
            <button class="btn btn-primary" :disabled="form.processing">{{ t('save') }}</button>
            <Link :href="route('visitor-services.categories.index', { locale })" class="btn btn-outline-secondary ms-2">{{ t('back') }}</Link>
        </div>
    </form>
</template>
