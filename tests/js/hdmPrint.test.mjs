import test from 'node:test'
import assert from 'node:assert/strict'
import axios from 'axios'
import { printHdmReceipt } from '../../resources/js/composables/useHdmPrint.js'

globalThis.route = () => '/crm/update'
const gateway = { url: '/gateway', token: 'test' }
const data = () => ({
    operation_id: 1,
    device: { id: 1 },
    cashier: { id: 1 },
    receipt: { useExtPOS: false, paidAmountCard: 40, paidAmount: 0, prePaymentAmount: 0 },
})
const receipt = () => ({ success: true, result: { crn: 'CRN', rseq: 10, total: 40, pos_response: { approved: 'true', amount: '40' } } })

async function run(printData, handler) {
    const calls = []
    const original = axios.post
    axios.post = async (url, payload) => {
        calls.push({ url, payload })
        return handler(url, payload, calls)
    }
    try {
        return { result: await printHdmReceipt(printData, gateway, 'hy'), calls }
    } finally {
        axios.post = original
    }
}

test('an integrated card decrypt error sends one gateway request and keeps payment pending', async () => {
    const { result, calls } = await run(data(), url => url === '/crm/update'
        ? { data: { success: true, payment_status: 'pending' } }
        : { data: { success: false, error: 'DECRYPT_FAILED' } })
    assert.equal(calls.filter(call => call.url.startsWith('/gateway')).length, 1)
    assert.equal(calls[0].payload.force_login, true)
    assert.equal(calls[0].payload.session_key, null)
    assert.equal(result.success, false)
    assert.equal(result.pending, true)
})

test('a lost card response is saved as pending and never retried', async () => {
    const { result, calls } = await run(data(), url => {
        if (url === '/crm/update') return { data: { success: true } }
        throw new Error('timeout')
    })
    assert.equal(calls.length, 2)
    assert.equal(calls[1].payload.status, 'pending')
    assert.equal(result.pending, true)
})

test('gateway warning and empty socket response keep a charged card attempt pending', async () => {
    const gatewayOutput = '<br />Warning: socket_read timed out<br />'
        + JSON.stringify({ success: false, error: 'EMPTY_RESPONSE', new_session_key: 'secret-key', cashier_id: 4 })
    const { result, calls } = await run(data(), url => url === '/crm/update'
        ? { data: { success: true, payment_status: 'pending' } }
        : { data: gatewayOutput })

    assert.equal(calls.filter(call => call.url.startsWith('/gateway')).length, 1)
    assert.equal(calls[1].payload.status, 'pending')
    assert.equal(calls[1].payload.response.error, 'EMPTY_RESPONSE')
    assert.equal(calls[1].payload.response.new_session_key, undefined)
    assert.equal(calls[1].payload.response.raw_result, undefined)
    assert.equal(result.pending, true)
})

test('explicit bank decline marks the card attempt failed', async () => {
    const { result, calls } = await run(data(), url => url === '/crm/update'
        ? { data: { success: true, payment_status: 'failed' } }
        : { data: { success: false, result: { pos_response: { approved: false, amount: 40 } } } })

    assert.equal(calls[1].payload.status, 'failed')
    assert.equal(result.payment_status, 'failed')
    assert.equal(result.pending, false)
})

test('CRM failure does not overwrite the original successful gateway result', async () => {
    const { result, calls } = await run(data(), url => {
        if (url === '/crm/update') throw new Error('CRM unavailable')
        return { data: receipt() }
    })
    assert.equal(calls.length, 2)
    assert.equal(result.status_save_failed, true)
    assert.equal(result.result.result.pos_response.approved, 'true')
    assert.equal(calls[1].payload.response.crn, 'CRN')
})

test('JSON encoded nested receipt is normalized to an object', async () => {
    const { result, calls } = await run(data(), url => url === '/crm/update'
        ? { data: { success: true, payment_status: 'paid' } }
        : { data: { success: true, result: JSON.stringify(receipt().result) } })
    assert.equal(result.success, true)
    assert.equal(typeof calls[1].payload.response, 'object')
    assert.equal(calls[1].payload.response.pos_response.amount, '40')
})

test('a scalar gateway result cannot confirm a receipt', async () => {
    const { result, calls } = await run(data(), url => url === '/crm/update'
        ? { data: { success: true, payment_status: 'pending' } }
        : { data: { success: true, result: 'unexpected' } })
    assert.equal(result.success, false)
    assert.equal(calls[1].payload.status, 'pending')
    assert.equal(typeof calls[1].payload.response, 'object')
})

test('deferred receipt lookup does not contact the gateway or update CRM', async () => {
    const checking = { ...data(), receipt_check: { crn: 'CRN', rseq: '10' } }
    const { result, calls } = await run(checking, () => { throw new Error('No request expected') })
    assert.equal(result.success, false)
    assert.equal(result.pending, true)
    assert.equal(calls.length, 0)
})

test('a cashless failure code from the old gateway stays pending and never retries the card', async () => {
    const { result, calls } = await run(data(), url => url === '/crm/update'
        ? { data: { success: true, payment_status: 'pending', hdm_response_code: 164 } }
        : { data: { success: false, error: 'DECRYPT_FAILED', raw_hex: '000702021000a400000000' } })
    assert.equal(calls.length, 2)
    assert.equal(calls[1].payload.response.raw_hex, '000702021000a400000000')
    assert.equal(result.pending, true)
    assert.match(result.message, /164/)
})

test('cash retains its existing authentication retry', async () => {
    const cash = data()
    cash.receipt = { paidAmount: 40, paidAmountCard: 0 }
    let gatewayCalls = 0
    const { result, calls } = await run(cash, url => {
        if (url === '/crm/update') return { data: { success: true, payment_status: 'paid' } }
        gatewayCalls++
        return { data: gatewayCalls === 1 ? { success: false, error: 'DECRYPT_FAILED' } : receipt() }
    })
    assert.equal(result.success, true)
    assert.equal(gatewayCalls, 2)
    assert.equal(calls[1].payload.force_login, true)
})
