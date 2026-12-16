<script setup>
import { translate } from '/resources/js/trans'
import { Head, Link, useForm, usePage } from '@inertiajs/vue3'
import { computed, nextTick, ref, watch } from 'vue'
import AppLayout from '@/Layouts/Index.vue'

const props = defineProps({ product: { type: Object, required: true } })
const page = usePage()
const locale = page.props.locale ?? page.props.lang ?? 'hy'
const t = (key, replacements = {}) => translate(page.props.translations, `app.${key}`, replacements)
const stocks = computed(() => props.product.warehouse_stocks ?? [])
const selectedStock = computed(() => stocks.value.find((stock) => Number(stock.warehouse_id) === Number(form.warehouse_id)))
const productName = computed(() => props.product.translations?.find((item) => item.locale === locale)?.name
    ?? props.product.translations?.[0]?.name ?? `#${props.product.id}`)
const isQr = computed(() => Boolean(props.product.is_qr_type))
const qrInputs = ref([])
const form = useForm({
    warehouse_id: stocks.value[0]?.warehouse_id ?? '',
    quantity: 1,
    qr_codes: isQr.value ? [''] : [],
})

watch(() => form.quantity, (quantity) => {
    if (Number(quantity) > 30) form.quantity = 30
    if (!isQr.value) return
    const count = Math.min(30, Math.max(0, Math.trunc(Number(quantity) || 0)))
    form.qr_codes = Array.from({ length: count }, (_, index) => form.qr_codes[index] ?? '')
    nextTick(() => qrInputs.value.find((input, index) => input && !form.qr_codes[index])?.focus())
})

const advanceQrInput = (index) => {
    if (form.qr_codes[index]?.trim()) nextTick(() => qrInputs.value[index + 1]?.focus())
}

const submit = () => {
    form.post(route('products.batches.store', { locale, id: props.product.id }))
}
</script>

<template>
    <Head :title="t('inventory.receive_batch')" />
    <AppLayout>
        <div class="card">
            <div class="card-header">
                <h5 class="mb-1">{{ t('inventory.receive_batch') }}</h5>
                <div class="text-muted">{{ productName }}</div>
            </div>
            <div class="card-body">
                <form @submit.prevent="submit">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">{{ t('inventory.warehouse') }}</label>
                            <select v-model="form.warehouse_id" class="form-select" disabled>
                                <option v-for="stock in stocks.slice(0, 1)" :key="stock.id" :value="stock.warehouse_id">
                                    {{ stock.warehouse?.name ?? `#${stock.warehouse_id}` }}
                                </option>
                            </select>
                            <div class="text-danger">{{ form.errors.warehouse_id }}</div>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">{{ t('inventory.current_stock') }}</label>
                            <input class="form-control" :value="selectedStock?.quantity ?? 0" disabled />
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">{{ t('inventory.quantity') }}</label>
                            <input v-model="form.quantity" type="number" min="1" step="1"
                                max="30" class="form-control" @wheel.prevent />
                            <div class="text-danger">{{ form.errors.quantity }}</div>
                        </div>
                        <div v-if="isQr" class="col-12 mb-3">
                            <label class="form-label">{{ t('inventory.scan_each_unit_qr') }}</label>
                            <div class="row g-2">
                                <div v-for="(_, index) in form.qr_codes" :key="index" class="col-md-4">
                                    <input :ref="el => qrInputs[index] = el" v-model.trim="form.qr_codes[index]"
                                        type="text" class="form-control"
                                        :placeholder="`${t('inventory.qr_code')} #${index + 1}`"
                                        @keydown.enter.prevent="advanceQrInput(index)"
                                        @change="advanceQrInput(index)" />
                                    <div class="text-danger">{{ form.errors[`qr_codes.${index}`] }}</div>
                                </div>
                            </div>
                            <div class="text-danger">{{ form.errors.qr_codes }}</div>
                        </div>
                    </div>
                    <div class="d-flex gap-2">
                        <button class="btn btn-primary" type="submit" :disabled="form.processing || !stocks.length">
                            {{ t('inventory.receive_batch_submit') }}
                        </button>
                        <Link class="btn btn-outline-secondary" :href="route('products.index', { locale })">
                            {{ t('inventory.product_list') }}
                        </Link>
                    </div>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
