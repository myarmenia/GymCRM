<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import Index from '@/Layouts/Index.vue';
import { printHdmReceipt } from '@/composables/useHdmPrint';
import { useTrans } from '/resources/js/trans';
import axios from 'axios';

const props = defineProps({ person: Object, services: Array, gateway: Object });
const page = usePage();
const locale = computed(() => page.props.locale ?? page.props.lang ?? 'hy');
const t = key => useTrans('app.visitor_services.' + key);
const today = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Yerevan', year: 'numeric', month: '2-digit', day: '2-digit',
}).format(new Date());
const form = useForm({
    visitor_service_id: '', quantity: 1, starts_on: today, ends_on: today,
    payment_method: 'cash', is_hdm: false, hdm_processed_externally: false,
});
const selected = computed(() => props.services.find(service => Number(service.id) === Number(form.visitor_service_id)));
const total = computed(() => Math.round(Number(selected.value?.price ?? 0) * 100) * Number(form.quantity || 0) / 100);
const selling = ref(false);
const saved = ref(false);
const message = ref('');
const sell = async () => {
    if (selling.value || saved.value) return;
    selling.value = true;
    message.value = '';
    form.clearErrors();
    try {
        const response = await axios.post(route('visitor-services.sales.person.store', {
            locale: locale.value, person: props.person.id,
        }), form.data());
        saved.value = true;
        if (response.data.need_print && response.data.print_data) {
            const printed = await printHdmReceipt(response.data.print_data, props.gateway, locale.value);
            if (!printed.success) message.value = printed.message ?? t('receipt_failed');
        }
        if (response.data.print_error) message.value = response.data.print_error;
        if (!message.value) {
            router.visit(route('visitor-services.sales.index', { locale: locale.value }));
        }
    } catch (error) {
        if (error.response?.status === 422) {
            form.setError(error.response.data.errors ?? {});
        } else {
            message.value = error.response?.data?.message ?? t('sale_failed');
        }
    } finally {
        selling.value = false;
    }
};
const money = value => Number(value ?? 0).toLocaleString(locale.value === 'hy' ? 'hy-AM' : locale.value === 'ru' ? 'ru-RU' : 'en-US');
</script>

<template>
    <Head :title="t('sell')" />
    <Index>
        <template #header><h2 class="mb-0">{{ t('sell') }}</h2></template>
        <div class="container-fluid py-4">
            <form class="card" @submit.prevent="sell">
                <div class="card-body">
                    <h5>{{ t('visitor') }}: {{ person.name }} {{ person.surname }}</h5>
                    <p v-if="person.phone" class="text-muted">{{ person.phone }}</p>
                    <div v-if="!services.length" class="alert alert-warning">{{ t('no_active_services') }}</div>
                    <label class="form-label">{{ t('catalog') }}</label>
                    <select v-model="form.visitor_service_id" class="form-select" required>
                        <option value="">{{ t('select') }}</option>
                        <option v-for="service in services" :key="service.id" :value="service.id">
                            {{ service.name }}
                        </option>
                    </select>
                    <div class="text-danger small mb-3">{{ form.errors.visitor_service_id }}</div>
                    <div v-if="selected?.pricing_type" class="mb-3">
                        <label class="form-label">{{ selected.pricing_type === 'minute' ? t('minutes_to_sell') : t('visits_to_sell') }}</label>
                        <input v-model.number="form.quantity" type="number" min="1" :max="selected.pricing_type === 'minute' ? 1440 : 10000" step="1" class="form-control" required>
                        <div class="text-danger small">{{ form.errors.quantity }}</div>
                        <div class="mt-2 fw-semibold">{{ t('total_price') }}: {{ money(total) }}</div>
                    </div>
                    <p v-else-if="selected" class="text-muted">{{ t('minutes') }}: {{ selected.duration_minutes ?? '-' }} | {{ t('visits_limit') }}: {{ selected.visits_limit ?? '-' }} | {{ t('total_price') }}: {{ money(selected.price) }}</p>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">{{ t('starts_on') }}</label>
                            <input v-model="form.starts_on" type="date" class="form-control" required>
                            <div class="text-danger small">{{ form.errors.starts_on }}</div>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">{{ t('ends_on') }}</label>
                            <input v-model="form.ends_on" type="date" :min="form.starts_on" class="form-control" required>
                            <div class="text-danger small">{{ form.errors.ends_on }}</div>
                        </div>
                    </div>
                    <label class="form-label">{{ t('payment_method') }}</label>
                    <select v-model="form.payment_method" class="form-select mb-3">
                        <option value="cash">{{ t('cash') }}</option>
                        <option value="card">{{ t('card') }}</option>
                        <option value="transfer">{{ t('transfer') }}</option>
                    </select>
                    <label class="form-check mb-2">
                        <input v-model="form.is_hdm" type="checkbox" class="form-check-input">
                        <span class="form-check-label">{{ t('fiscal_receipt') }}</span>
                    </label>
                    <label v-if="form.is_hdm" class="form-check mb-3 ms-3">
                        <input v-model="form.hdm_processed_externally" type="checkbox" class="form-check-input">
                        <span class="form-check-label">{{ t('fiscalized_externally') }}</span>
                    </label>
                    <div class="text-danger small mb-2">{{ form.errors.is_hdm || form.errors.payment_method }}</div>
                    <div v-if="message" class="alert alert-info">{{ message }}</div>
                    <button class="btn btn-primary" :disabled="selling || saved || !services.length">{{ t('sell') }}</button>
                    <Link :href="route('person.list', { locale, section: 'clients' })" class="btn btn-outline-secondary ms-2">{{ t('back') }}</Link>
                    <Link v-if="saved" :href="route('visitor-services.sales.index', { locale })" class="btn btn-outline-primary ms-2">{{ t('sales') }}</Link>
                </div>
            </form>
        </div>
    </Index>
</template>
