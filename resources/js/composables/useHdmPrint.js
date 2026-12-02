import axios from 'axios'

const record = value => value !== null && typeof value === 'object' && !Array.isArray(value)
const decodeRecord = value => {
    if (record(value)) return value
    if (typeof value !== 'string') return null
    try {
        const decoded = JSON.parse(value)
        return record(decoded) ? decoded : null
    } catch {
        return null
    }
}
const isDecryptFailed = result => JSON.stringify(result?.result ?? result ?? {})
    .toLowerCase().includes('decrypt_failed')
const integratedCard = data => data.receipt?.useExtPOS === false && Number(data.receipt?.paidAmountCard) > 0

export const printHdmReceipt = async (printData, gateway, locale) => {
    // The existing gateway lookup command/response needs a protocol fix first.
    if (printData.receipt_check || printData.gateway_operation === 'get_receipt') {
        return { success: false, pending: true, message: 'Automatic receipt lookup is temporarily unavailable. Verify the bank operation and record its result in CRM.' }
    }
    const gatewayUrl = `${gateway.url}?token=${gateway.token}`
    const updateUrl = route('hdm.update_operation_status', { locale })
    const isIntegratedCard = integratedCard(printData)
    const saveResult = async (result, payload, status) => {
        const updateData = {
            operation_id: printData.operation_id,
            status,
            response: payload,
            crn: payload.crn === undefined ? null : String(payload.crn),
            rseq: payload.rseq === undefined ? null : String(payload.rseq),
        }
        if (result.new_session_key && result.cashier_id) {
            updateData.cashier_id = result.cashier_id
            updateData.new_session_key = result.new_session_key
        }
        const response = await axios.post(updateUrl, updateData)
        if (response.data?.success === false) throw new Error(response.data.message)
        return response.data
    }
    const send = async (forceLogin = false) => {
        const response = await axios.post(gatewayUrl, {
            op: printData.gateway_operation ?? 'print',
            device_id: printData.device.id,
            device_ip: printData.device.ip,
            device_port: printData.device.port,
            device_password: printData.device.password,
            session_key: forceLogin ? null : (printData.cashier.session_key ?? null),
            cashier_login: printData.cashier.login,
            cashier_pin: printData.cashier.pin,
            cashier_id: printData.cashier.id,
            force_login: forceLogin,
            payload: printData.receipt,
        }, { timeout: 180000 })
        return response.data
    }

    let raw
    try {
        // Refresh authentication before the first card request, never after a possible charge.
        raw = await send(isIntegratedCard)
        // A second print through an integrated POS can charge the card a second time.
        if (!isIntegratedCard && raw?.success === false && isDecryptFailed(raw)) {
            raw = await send(true)
        }
    } catch (error) {
        const message = error.response?.data?.message ?? error.message ?? 'HDM gateway connection failed.'
        try {
            await saveResult({}, { error: 'GATEWAY_CONNECTION_FAILED', message }, isIntegratedCard ? 'pending' : 'failed')
        } catch {
            // Keep the ambiguous operation pending if CRM is also unreachable.
        }
        return { success: false, pending: isIntegratedCard, message }
    }

    const result = decodeRecord(raw) ?? { success: false, error: 'INVALID_GATEWAY_RESPONSE', raw_result: raw }
    const decoded = result.result === undefined ? result : decodeRecord(result.result)
    const payload = decoded ? { ...decoded } : { error: 'INVALID_GATEWAY_RESPONSE', raw_result: result.result }
    // The session key has a separate, validated callback field.
    delete payload.new_session_key
    delete payload.cashier_id
    const fiscalSuccess = result.success === true && payload.crn !== undefined && payload.crn !== null
        && payload.crn !== '' && payload.rseq !== undefined && payload.rseq !== null && payload.rseq !== ''
    const status = fiscalSuccess ? 'success' : (result.success === true || !decoded ? 'pending' : 'failed')

    try {
        const saved = await saveResult(result, payload, status)
        if (isIntegratedCard && saved.payment_status !== 'paid') {
            return { success: false, pending: saved.payment_status !== 'cancelled', message: saved.payment_status === 'cancelled'
                ? 'The card payment was declined by the bank.'
                : saved.hdm_response_code === 164
                ? 'HDM reported a cashless payment failure (164). Verify the bank operation before another payment.'
                : 'Card payment is not confirmed. Check the terminal result before another payment.', result }
        }
    } catch (error) {
        // Do not overwrite a real gateway response with a CRM validation/network error.
        return {
            success: false,
            pending: true,
            status_save_failed: true,
            message: error.response?.data?.message ?? error.message ?? 'Could not save the HDM result in CRM.',
            result,
        }
    }

    return fiscalSuccess
        ? { success: true, result }
        : { success: false, message: result.message ?? payload.message ?? payload.error ?? 'HDM printing failed.', result }
}
