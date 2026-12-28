import assert from 'node:assert/strict'
import { test } from 'node:test'
import { nextTick, reactive, ref } from 'vue'
import { useManualDiscount } from '../../resources/js/composables/useManualDiscount.js'

function setup(base = 40000) {
    const price = ref(base)
    const form = reactive({ apply_discount: true, discount_type: 'percent', discount_value: null })
    return { price, form, ...useManualDiscount(form, price) }
}

test('the last edited field stays fixed as attached discounts change', async () => {
    const { price, form, percent, amount, appliedAmount } = setup()
    amount.value = 5000
    assert.equal(percent.value, 12.5)
    price.value = 30000
    await nextTick()
    assert.equal(form.discount_type, 'percent')
    assert.equal(form.discount_value, 16.66666667)
    assert.equal(amount.value, 5000)
    assert.equal(appliedAmount.value, 5000)

    percent.value = 12.5
    assert.equal(amount.value, 3750)
    price.value = 32000
    await nextTick()
    assert.equal(form.discount_value, 12.5)
    assert.equal(amount.value, 4000)

    amount.value = 3200.25
    price.value = 40000
    await nextTick()
    assert.equal(amount.value, 3200.25)
    assert.equal(form.discount_value, 8.000625)
})

test('caps the applied discount and restores the entered amount when the price recovers', async () => {
    const { price, percent, amount } = setup()
    amount.value = 5000
    price.value = 3000
    await nextTick()
    assert.equal(amount.value, 3000)
    assert.equal(percent.value, 100)
    price.value = 0
    await nextTick()
    assert.equal(percent.value, 0)
    assert.equal(amount.value, 0)
    price.value = 40000
    await nextTick()
    assert.equal(amount.value, 5000)
    assert.equal(percent.value, 12.5)
})

test('clearing or disabling the discount resets both fields', async () => {
    const { price, form, percent, amount, appliedAmount } = setup()
    percent.value = 15
    amount.value = ''
    assert.equal(percent.value, null)
    amount.value = 1000
    percent.value = ''
    assert.equal(amount.value, null)
    amount.value = 200
    form.apply_discount = false
    await nextTick()
    price.value = 18000
    form.apply_discount = true
    await nextTick()
    assert.equal(form.discount_value, null)
    assert.equal(amount.value, null)
    assert.equal(appliedAmount.value, 0)
})

test('limits percentages and amounts and retains eight decimal places for the sale', () => {
    const { form, percent, amount } = setup(30000)
    percent.value = 110
    assert.equal(percent.value, 100)
    amount.value = -50
    assert.equal(amount.value, 0)
    amount.value = 50000
    assert.equal(amount.value, 30000)
    amount.value = 8000
    assert.equal(form.discount_value, 26.66666667)
    assert.equal(amount.value, 8000)
    percent.value = 26.66666667
    assert.equal(amount.value, 8000)
})
