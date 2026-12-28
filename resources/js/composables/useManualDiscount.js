import { computed, ref, watch } from 'vue'
import { normalizeMoney } from '../utils/membershipSalary.js'

const normalizePercent = value => Math.round(Math.min(100, Math.max(0, value)) * 1e8) / 1e8

export function useManualDiscount(form, price) {
    // Only a user edit changes which field stays fixed when attached discounts change.
    const enteredAmount = ref(null)
    const maxAmount = computed(() => normalizeMoney(price.value))

    const percent = computed({
        get: () => form.discount_value,
        set(value) {
            enteredAmount.value = null
            form.discount_value = value === '' ? null : normalizePercent(value)
        },
    })

    const appliedAmount = computed(() => {
        if (!form.apply_discount) return 0
        if (enteredAmount.value !== null) return Math.min(enteredAmount.value, price.value)
        return price.value * percent.value / 100
    })

    const amount = computed({
        get: () => percent.value === null ? null : normalizeMoney(appliedAmount.value),
        set(value) {
            if (value === '') {
                percent.value = ''
                return
            }
            enteredAmount.value = Math.min(normalizeMoney(value), maxAmount.value)
            updatePercent()
        },
    })

    function updatePercent() {
        if (enteredAmount.value === null) return
        form.discount_value = price.value > 0 ? normalizePercent(enteredAmount.value / price.value * 100) : 0
    }

    watch(price, updatePercent)

    watch(() => form.apply_discount, enabled => {
        if (!enabled) percent.value = ''
    })

    return { percent, amount, maxAmount, appliedAmount }
}
