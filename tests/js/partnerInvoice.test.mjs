import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { runInNewContext } from 'node:vm'
import { Blob } from 'node:buffer'
import { computed, nextTick, reactive, ref, watch } from 'vue'

const source = readFileSync(new URL('../../resources/js/Pages/Reports/PartnerMembershipSales.vue', import.meta.url), 'utf8')
const script = source.match(/<script setup>([\s\S]*?)<\/script>/)[1].replace(/^import .*\r?\n/gm, '')

function setup(post, put = async () => {}) {
    const events = []
    const defaults = { supplier_tax_number: '', recipient_name: 'Recipient', number: '', issued_on: '2026-12-07' }
    const props = {
        filters: { partner_id: '2', start_date: '2026-12-01', end_date: '2026-12-31' }, partners: [],
        invoiceForm: { defaults, partners: [{ id: 2, gym_id: 1, defaults }], persistentFields: ['supplier_tax_number', 'recipient_name'],
            groups: [{ key: 'supplier', fields: [{ key: 'supplier_tax_number' }] }] },
    }
    const scope = runInNewContext(script + '\n;({ downloadInvoice, saveInvoiceSettings, invoicePartnerId, savedInvoicePartners, invoiceNotice, invoiceSaving, invoiceError, invoiceFieldErrors, invoiceSectionRefs, invoiceInputRefs, invoiceLoading, invoiceDetails, invoiceCorrection, invoiceAdvanced, invoiceFields })', {
        computed, nextTick, reactive, ref, watch, Blob,
        defineProps: () => props,
        usePage: () => ({ props: { locale: 'hy', translations: {} } }),
        translate: (_, key) => key,
        route: () => '/invoice',
        router: {}, axios: { post, put },
        URL: { createObjectURL: () => { events.push('blob'); return 'blob:test' }, revokeObjectURL: () => events.push('revoke') },
        document: { body: { appendChild: () => events.push('append') }, createElement: () => ({ click: () => events.push('download'), remove: () => events.push('remove') }) },
        setTimeout: callback => callback(),
    })
    return { ...scope, props, events }
}

test('download submits optional blank fields and creates the PDF download', async () => {
    let payload
    const state = setup(async (_, input) => {
        payload = input
        return { data: new Blob(['%PDF-test']), headers: { 'content-type': 'application/pdf' } }
    })
    await state.downloadInvoice()
    assert.equal(payload.partner_id, '2')
    assert.equal(payload.supplier_tax_number, '')
    assert.ok(state.events.includes('download'))
    assert.equal(state.invoiceLoading.value, false)
    assert.equal(state.invoiceError.value, '')
})

test('saving remembers only reusable fields and keeps current document values', async () => {
    let payload
    const state = setup(async () => {}, async (_, input) => {
        payload = input
        return { data: { message: 'Saved', partners: [{ id: 2, gym_id: 1, defaults: { recipient_name: 'Saved recipient', supplier_tax_number: '01234567' } }] } }
    })
    state.invoiceDetails.recipient_name = 'Saved recipient'
    state.invoiceDetails.number = 'CURRENT-123'
    await state.saveInvoiceSettings()
    assert.equal(payload.recipient_name, 'Saved recipient')
    assert.equal(payload.number, undefined)
    assert.equal(payload.issued_on, undefined)
    assert.equal(state.invoiceDetails.number, 'CURRENT-123')
    assert.equal(state.invoiceDetails.supplier_tax_number, '01234567')
    assert.equal(state.invoiceNotice.value, 'Saved')
    assert.equal(state.invoiceSaving.value, false)
    state.invoiceDetails.recipient_name = 'Unsaved edit'
    assert.equal(state.invoiceNotice.value, '')
    state.invoicePartnerId.value = ''
    await nextTick()
    state.invoicePartnerId.value = '2'
    await nextTick()
    assert.equal(state.invoiceDetails.recipient_name, 'Saved recipient')
})

test('failed save exposes field errors without showing a saved notice', async () => {
    const state = setup(async () => {}, async () => {
        throw { response: { status: 422, data: { errors: { supplier_tax_number: ['Invalid tax ID'] } } } }
    })
    state.invoiceSectionRefs.supplier = { open: false }
    await state.saveInvoiceSettings()
    assert.equal(state.invoiceError.value, 'Invalid tax ID')
    assert.equal(state.invoiceSectionRefs.supplier.open, true)
    assert.equal(state.invoiceNotice.value, '')
    assert.equal(state.invoiceSaving.value, false)
})

test('correction and advanced fields are hidden until explicitly enabled', async () => {
    let payload
    const state = setup(async (_, input) => {
        payload = input
        return { data: new Blob(['%PDF-test']), headers: { 'content-type': 'application/pdf' } }
    })
    const group = { fields: ['number', 'issued_on', 'corrected_series', 'corrected_number', 'corrected_issued_on', 'hdm_receipt_number'].map(key => ({ key })) }
    assert.deepEqual(Array.from(state.invoiceFields(group), field => field.key), ['number', 'issued_on'])
    state.invoiceDetails.number = 'MANUAL-42'
    state.invoiceDetails.corrected_number = 'OLD-7'
    await state.downloadInvoice()
    assert.equal(payload.number, 'MANUAL-42')
    assert.equal(payload.corrected_number, undefined)
    state.invoiceCorrection.value = true
    assert.ok(state.invoiceFields(group).some(field => field.key === 'corrected_number'))
    await state.downloadInvoice()
    assert.equal(payload.corrected_number, 'OLD-7')
    state.invoiceCorrection.value = false
    await nextTick()
    assert.equal(state.invoiceDetails.corrected_number, '')
    state.invoiceAdvanced.value = true
    assert.ok(state.invoiceFields(group).some(field => field.key === 'hdm_receipt_number'))
})

test('invalid data opens the collapsed section and focuses its visible error', async () => {
    const message = 'ՀՎՀՀ-ն պետք է լինի 8 նիշ։'
    const state = setup(async () => {
        throw { response: { status: 422, data: new Blob([JSON.stringify({ errors: { supplier_tax_number: [message] } })]) } }
    })
    const section = { open: false }
    let focused = false
    let scrolled = false
    state.invoiceSectionRefs.supplier = section
    state.invoiceInputRefs.supplier_tax_number = {
        scrollIntoView() { scrolled = true },
        focus() { assert.equal(state.invoiceLoading.value, false); assert.equal(section.open, true); focused = true },
    }
    await state.downloadInvoice()
    assert.equal(state.invoiceError.value, message)
    assert.equal(state.invoiceFieldErrors.value.supplier_tax_number[0], message)
    assert.equal(section.open, true)
    assert.ok(focused && scrolled)
    assert.equal(state.events.includes('download'), false)
    // Native constraint validation must not prevent this handler from exposing errors.
    assert.match(source, /<form[^>]*novalidate[^>]*@submit\.prevent="downloadInvoice"/)
})
