<script setup>
import { visitList } from '@/utils/listPagination';
import { computed, nextTick, reactive, ref, watch } from 'vue'
import axios from 'axios'
import { Head, Link, usePage } from '@inertiajs/vue3'
import Index from '@/Layouts/Index.vue'
import Pagination from '@/Components/Pagination.vue'
import { translate } from '/resources/js/trans'

const props = defineProps({ sales: Object, summary: Object, filters: Object, partners: Array, gyms: Array, invoiceForm: Object })
const page = usePage()
const canSaveInvoiceSettings = computed(() => page.props.sectionCapabilities?.partner_invoice_settings ?? true)
const locale = computed(() => page.props.locale ?? 'hy')
const t = key => translate(page.props.translations, 'app.partner_sales.' + key)
const form = reactive({ ...props.filters })
watch(() => props.filters, filters => Object.assign(form, filters))
const query = () => Object.fromEntries(Object.entries(form).filter(([, value]) => value !== '' && value !== null))
const apply = () => visitList(route('reports.partner-membership-sales', { locale: locale.value }), query(), { preserveState: true, replace: true })
const exportUrl = computed(() => route('reports.partner-membership-sales.export', { locale: locale.value, ...props.filters }))
const partners = computed(() => form.gym_id ? props.partners.filter(partner => Number(partner.gym_id) === Number(form.gym_id)) : props.partners)
const savedInvoicePartners = ref(props.invoiceForm?.partners ?? [])
watch(() => props.invoiceForm?.partners, value => { savedInvoicePartners.value = value ?? [] })
const invoicePartners = computed(() => {
    const available = savedInvoicePartners.value
    return props.filters.gym_id ? available.filter(partner => Number(partner.gym_id) === Number(props.filters.gym_id)) : available
})
const invoicePartnerId = ref(/^\d+$/.test(String(props.filters.partner_id)) ? props.filters.partner_id : '')
const invoiceDetails = reactive({ ...props.invoiceForm?.defaults })
const invoiceLoading = ref(false)
const invoiceSaving = ref(false)
const invoiceBusy = computed(() => invoiceLoading.value || invoiceSaving.value)
const invoiceNotice = ref('')
const invoiceError = ref('')
const invoiceFieldErrors = ref({})
const invoiceInputRefs = {}
const invoiceSectionRefs = {}
const invoiceCorrection = ref(false)
const invoiceAdvanced = ref(false)
const correctionFields = ['corrected_series', 'corrected_number', 'corrected_issued_on']
const advancedFields = ['contract_date', 'additional_info', 'hdm_receipt_number']
const invoiceFields = group => group.fields.filter(field => (invoiceCorrection.value || !correctionFields.includes(field.key)) && (invoiceAdvanced.value || !advancedFields.includes(field.key)))
watch(invoiceCorrection, enabled => {
    if (!enabled) for (const key of correctionFields) invoiceDetails[key] = ''
})
const invoiceWarnings = computed(() => invoicePartners.value.find(partner => Number(partner.id) === Number(invoicePartnerId.value))?.warnings ?? [])
watch(invoicePartners, available => {
    if (!available.some(partner => Number(partner.id) === Number(invoicePartnerId.value))) invoicePartnerId.value = ''
})
watch(invoicePartnerId, value => {
    invoiceError.value = ''
    invoiceNotice.value = ''
    invoiceFieldErrors.value = {}
    const defaults = invoicePartners.value.find(partner => Number(partner.id) === Number(value))?.defaults ?? props.invoiceForm?.defaults ?? {}
    for (const key of Object.keys(defaults)) {
        if (key.startsWith('supplier_') || key.startsWith('recipient_') || [...(props.invoiceForm?.persistentFields ?? []), 'contract_number', 'via_name', 'power_number', 'power_date'].includes(key)) invoiceDetails[key] = defaults[key] ?? ''
    }
}, { immediate: true })
watch(() => props.filters.end_date, (value, previous) => {
    if (invoiceDetails.service_date === previous) invoiceDetails.service_date = value
})
watch(invoiceDetails, () => { invoiceNotice.value = '' }, { deep: true, flush: 'sync' })
const showInvoiceError = async (error, fallback) => {
    invoiceError.value = t(fallback)
    if (error.response?.status !== 422) return
    try {
        const body = error.response.data instanceof Blob ? JSON.parse(await error.response.data.text()) : error.response.data
        invoiceFieldErrors.value = body.errors ?? {}
        invoiceError.value = Object.values(invoiceFieldErrors.value).flat().join(' ') || t(fallback)
        for (const group of props.invoiceForm?.groups ?? []) {
            if (group.fields.some(field => invoiceFieldErrors.value[field.key]) && invoiceSectionRefs[group.key]) invoiceSectionRefs[group.key].open = true
        }
        if (correctionFields.some(key => invoiceFieldErrors.value[key])) invoiceCorrection.value = true
        if (advancedFields.some(key => invoiceFieldErrors.value[key])) invoiceAdvanced.value = true
        invoiceLoading.value = false
        invoiceSaving.value = false
        await nextTick()
        const input = invoiceInputRefs[Object.keys(invoiceFieldErrors.value)[0]]
        input?.scrollIntoView({ behavior: 'smooth', block: 'center' })
        input?.focus({ preventScroll: true })
    } catch { /* Keep the translated fallback message. */ }
}
const saveInvoiceSettings = async () => {
    if (!canSaveInvoiceSettings.value || !invoicePartnerId.value || invoiceBusy.value) return
    invoiceSaving.value = true
    invoiceError.value = ''
    invoiceFieldErrors.value = {}
    invoiceNotice.value = ''
    try {
        const details = Object.fromEntries((props.invoiceForm?.persistentFields ?? []).map(key => [key, invoiceDetails[key] ?? '']))
        const response = await axios.put(route('reports.partner-membership-sales.invoice-settings', { locale: locale.value }),
            { ...details, partner_id: invoicePartnerId.value, end_date: props.filters.end_date }, { headers: { Accept: 'application/json' } })
        if (!Array.isArray(response.data?.partners)) throw new Error('Unexpected response')
        savedInvoicePartners.value = response.data.partners
        const saved = savedInvoicePartners.value.find(partner => Number(partner.id) === Number(invoicePartnerId.value))
        for (const key of props.invoiceForm?.persistentFields ?? []) invoiceDetails[key] = saved?.defaults[key] ?? ''
        invoiceNotice.value = response.data.message || t('invoice_settings_saved')
    } catch (error) {
        await showInvoiceError(error, 'invoice_save_error')
    } finally {
        invoiceSaving.value = false
    }
}
const downloadInvoice = async () => {
    if (!invoicePartnerId.value || invoiceBusy.value) return
    invoiceLoading.value = true
    invoiceError.value = ''
    invoiceFieldErrors.value = {}
    try {
        const response = await axios.post(route('reports.partner-membership-sales.invoice', { locale: locale.value }),
            { ...Object.fromEntries(Object.entries(invoiceDetails).filter(([key]) => invoiceCorrection.value || !correctionFields.includes(key))), partner_id: invoicePartnerId.value, start_date: props.filters.start_date, end_date: props.filters.end_date }, {
            responseType: 'blob',
            headers: { Accept: 'application/json' },
        })
        if (!response.headers['content-type']?.includes('application/pdf')) throw new Error('Unexpected response')
        const url = URL.createObjectURL(response.data)
        const link = document.createElement('a')
        link.href = url
        link.download = response.headers['content-disposition']?.match(/filename="([^"]+)"/)?.[1] ?? 'partner-invoice.pdf'
        document.body.appendChild(link)
        link.click()
        link.remove()
        setTimeout(() => URL.revokeObjectURL(url), 1000)
    } catch (error) {
        await showInvoiceError(error, 'invoice_error')
    } finally {
        invoiceLoading.value = false
    }
}
const money = value => Number(value ?? 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const moneyFields = ['total', 'transferred', 'other_paid', 'refunded', 'net_paid', 'balance']
</script>

<template>
    <Head :title="t('report_title')" />
    <Index>
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center gap-3">
                <h5 class="mb-0">{{ t('report_title') }}</h5>
                <a :href="exportUrl" class="btn btn-outline-primary">{{ t('export') }}</a>
            </div>
            <form class="card-body" @submit.prevent="apply">
                <div class="row g-3">
                    <div class="col-md-2">
                        <label for="partner-report-from" class="form-label">{{ t('from') }}</label>
                        <input id="partner-report-from" v-model="form.start_date" type="date" class="form-control" required />
                    </div>
                    <div class="col-md-2">
                        <label for="partner-report-to" class="form-label">{{ t('to') }}</label>
                        <input id="partner-report-to" v-model="form.end_date" type="date" class="form-control" :min="form.start_date" required />
                    </div>
                    <div class="col-md-3">
                        <label for="partner-report-partner" class="form-label">{{ t('partner') }}</label>
                        <select id="partner-report-partner" v-model="form.partner_id" class="form-select">
                            <option value="">{{ t('all_partners') }}</option>
                            <option value="all">{{ t('all_transfers') }}</option>
                            <option value="none">{{ t('without_partner') }}</option>
                            <option v-for="partner in partners" :key="partner.id" :value="partner.id">{{ partner.name }}</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label for="partner-report-search" class="form-label">{{ t('search') }}</label>
                        <input id="partner-report-search" v-model="form.search" class="form-control" maxlength="100" />
                    </div>
                    <div class="col-md-2">
                        <label for="partner-report-status" class="form-label">{{ t('status') }}</label>
                        <select id="partner-report-status" v-model="form.payment_status" class="form-select">
                            <option value="">{{ t('all_statuses') }}</option>
                            <option v-for="status in ['paid', 'partial', 'unpaid', 'pending', 'cancelled', 'refunded']" :key="status" :value="status">{{ t(status === 'refunded' ? 'refunded_status' : status) }}</option>
                        </select>
                    </div>
                    <div v-if="gyms.length" class="col-md-3">
                        <label for="partner-report-gym" class="form-label">{{ t('gym') }}</label>
                        <select id="partner-report-gym" v-model="form.gym_id" class="form-select" @change="form.partner_id = ''">
                            <option value="">{{ t('all_gyms') }}</option>
                            <option v-for="gym in gyms" :key="gym.id" :value="gym.id">{{ gym.name }}</option>
                        </select>
                    </div>
                    <div class="col-12">
                        <button class="btn btn-primary" type="submit">{{ t('filter') }}</button>
                        <p class="text-muted small mt-3 mb-0">{{ t('date_help') }}</p>
                        <p v-for="(error, key) in page.props.errors" :key="key" class="text-danger mt-2 mb-0">{{ error }}</p>
                    </div>
                </div>
            </form>
        </div>

        <div class="card mb-4">
            <h5 class="card-header">{{ t('invoice_title') }}</h5>
            <form class="card-body" novalidate @submit.prevent="downloadInvoice">
                <p class="mb-3">{{ t('invoice_period') }}: <strong>{{ filters.start_date }} - {{ filters.end_date }}</strong></p>
                <div class="row g-3 align-items-end">
                    <div class="col-md-6">
                        <label for="partner-invoice-partner" class="form-label">{{ t('partner') }}</label>
                        <select id="partner-invoice-partner" v-model="invoicePartnerId" class="form-select" :disabled="invoiceBusy" required>
                            <option value="" disabled>{{ t('select_partner') }}</option>
                            <option v-for="partner in invoicePartners" :key="partner.id" :value="partner.id">{{ partner.name }}</option>
                        </select>
                    </div>
                    <div class="col-md-6 d-flex gap-2 flex-wrap">
                        <button type="submit" class="btn btn-outline-primary" :disabled="!invoicePartnerId || invoiceBusy">
                            {{ t(invoiceLoading ? 'invoice_loading' : 'invoice_export') }}
                        </button>
                        <button v-if="canSaveInvoiceSettings" type="button" class="btn btn-primary" :disabled="!invoicePartnerId || invoiceBusy" @click="saveInvoiceSettings">
                            {{ t(invoiceSaving ? 'invoice_saving_settings' : 'invoice_save_settings') }}
                        </button>
                    </div>
                </div>
                <p v-for="warning in invoiceWarnings" :key="warning" class="text-warning mt-3 mb-0">{{ warning }}</p>
                <p v-if="invoiceError" class="text-danger mt-3 mb-0" role="alert">{{ invoiceError }}</p>
                <p v-if="invoiceNotice" class="text-success mt-3 mb-0" role="status">{{ invoiceNotice }}</p>
                <p v-if="canSaveInvoiceSettings" class="text-muted small mt-3 mb-0">{{ t('invoice_save_help') }}</p>
                <fieldset class="mt-3" :disabled="!invoicePartnerId || invoiceBusy">
                    <details v-for="group in invoiceForm?.groups ?? []" :key="group.key" :ref="element => { invoiceSectionRefs[group.key] = element }" class="border rounded p-3 mb-3" :open="group.key === 'document'">
                        <summary class="fw-semibold">{{ group.title }}</summary>
                        <div v-if="group.key === 'document'" class="form-check mt-3">
                            <input id="invoice-show-advanced" v-model="invoiceAdvanced" type="checkbox" class="form-check-input" />
                            <label for="invoice-show-advanced" class="form-check-label">{{ t('invoice_show_advanced') }}</label>
                        </div>
                        <div v-if="group.key === 'document'" class="form-check mt-3">
                            <input id="invoice-is-correction" v-model="invoiceCorrection" type="checkbox" class="form-check-input" />
                            <label for="invoice-is-correction" class="form-check-label">{{ t('invoice_is_correction') }}</label>
                            <p class="text-muted small mb-0">{{ t('invoice_correction_help') }}</p>
                        </div>
                        <div class="row g-3 mt-1">
                            <div v-for="field in invoiceFields(group)" :key="field.key" :class="field.type === 'textarea' ? 'col-md-12' : 'col-md-6 col-xl-4'">
                                <label :for="'invoice-' + field.key" class="form-label">{{ field.label }}</label>
                                <textarea v-if="field.type === 'textarea'" :id="'invoice-' + field.key" :ref="element => { invoiceInputRefs[field.key] = element }" v-model="invoiceDetails[field.key]" class="form-control" :class="{ 'is-invalid': invoiceFieldErrors[field.key] }" :aria-invalid="!!invoiceFieldErrors[field.key]" :aria-describedby="invoiceFieldErrors[field.key] ? 'invoice-error-' + field.key : undefined" :maxlength="field.max" rows="2" />
                                <input v-else :id="'invoice-' + field.key" :ref="element => { invoiceInputRefs[field.key] = element }" v-model="invoiceDetails[field.key]" :type="field.type" :maxlength="field.max" :pattern="field.pattern" :min="field.type === 'number' ? 0 : undefined" :max="field.type === 'number' ? 100 : undefined" :step="field.type === 'number' ? 'any' : undefined" :inputmode="field.pattern ? 'numeric' : undefined" class="form-control" :class="{ 'is-invalid': invoiceFieldErrors[field.key] }" :aria-invalid="!!invoiceFieldErrors[field.key]" :aria-describedby="invoiceFieldErrors[field.key] ? 'invoice-error-' + field.key : undefined" />
                                <div v-if="invoiceFieldErrors[field.key]" :id="'invoice-error-' + field.key" class="invalid-feedback">{{ invoiceFieldErrors[field.key].join(' ') }}</div>
                            </div>
                        </div>
                    </details>
                </fieldset>
                <p class="text-muted small mt-3 mb-0">{{ t('invoice_help') }}</p>
            </form>
        </div>

        <div class="row g-3 mb-4">
            <div v-for="field in ['count', ...moneyFields]" :key="field" class="col-sm-6 col-lg-3">
                <div class="card h-100"><div class="card-body">
                    <div class="text-muted mb-2">{{ t(field) }}</div>
                    <h5 class="mb-0">{{ field === 'count' ? summary[field] : money(summary[field]) }}</h5>
                </div></div>
            </div>
        </div>

        <div class="card">
            <TableScroll>
                <table class="table table-bordered align-middle text-nowrap">
                    <thead><tr>
                        <th>ID</th>
                        <th>{{ t('details') }}</th>
                        <th v-for="field in ['sold_at', 'partner', 'customer', 'membership', 'gym', ...moneyFields, 'status']" :key="field">{{ t(field) }}</th>
                    </tr></thead>
                    <tbody>
                        <tr v-for="sale in sales.data" :key="sale.id">
                            <td>{{ sale.id }}</td>
                            <td><Link :href="route('membership_sale.payments', { locale, id: sale.id })" class="btn btn-sm btn-label-primary">{{ t('details') }}</Link></td>
                            <td v-for="field in ['sold_at', 'partner', 'customer', 'membership', 'gym']" :key="field">{{ sale[field] }}</td>
                            <td v-for="field in moneyFields" :key="field">{{ money(sale[field]) }}</td>
                            <td>{{ sale.status }}</td>
                        </tr>
                        <tr v-if="!sales.data.length"><td colspan="14" class="text-center text-muted py-4">{{ t('no_sales') }}</td></tr>
                    </tbody>
                </table>
            </TableScroll>
            <div class="card-footer"><Pagination :paginator="sales" list="sales" /></div>
        </div>
    </Index>
</template>
