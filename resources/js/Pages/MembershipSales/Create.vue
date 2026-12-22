<script setup>
import { useMembershipAccess } from '@/composables/useMembershipAccess'
import { translate } from '/resources/js/trans'
import { computed, ref, watch } from 'vue'
import Index from '@/Layouts/Index.vue'
import InputError from '@/Components/InputError.vue'
import InputLabel from '@/Components/InputLabel.vue'
import PaymentReminderModal from '@/Components/PaymentReminderModal.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import { useAlert } from '@/composables/useAlert'
import { printHdmReceipt } from '@/composables/useHdmPrint'
import axios from 'axios'
import { Head, router, useForm, usePage } from '@inertiajs/vue3'
import {
    addDaysToYmd,
    addMonthsToYmd,
    todayInYerevan,
} from '@/utils/yerevanDate'

const page = usePage()
const membershipCan = useMembershipAccess()
const t = (key, replacements = {}) => translate(page.props.translations, `app.${key}`, replacements)
const currentLocale = computed(() => page.props.lang ?? page.props.locale ?? 'hy')
const alert = useAlert()

const props = defineProps({
    singleVisitOnly: { type: Boolean, default: false },
    defaultIsHdm: { type: Boolean, default: true },
    membershipPlans: {
        type: Array,
        default: () => [],
    },
    membershipStartModes: { type: Object, default: () => ({}) },
    people: {
        type: Array,
        default: () => [],
    },
    selectedPerson: {
        type: Object,
        default: null,
    },
    salesManagers: {
        type: Array,
        default: () => [],
    },
    currentSalesManagerId: {
        type: Number,
        default: null,
    },
    salesManagerOptional: {
        type: Boolean,
        default: false,
    },
    contactTransferGymIds: {
        type: Array,
        default: () => [],
    },
    contactNoteManagerIdsByGym: {
        type: Object,
        default: () => ({}),
    },
    customerMemberships: {
        type: Array,
        default: () => [],
    },
    trainers: {
        type: Array,
        default: () => [],
    },
    partners: { type: Array, default: () => [] },
    paymentMethods: {
        type: Array,
        default: () => [],
    },
    discountTypes: {
        type: Array,
        default: () => [],
    },
    reminderUsers: {
        type: Array,
        default: () => [],
    },
    defaultReminderRecipientIds: {
        type: Array,
        default: () => [],
    },
    gateway: {
        type: Object,
        default: () => ({
            url: 'http://localhost/hdm-gateway/index.php',
            token: '',
        }),
    },
})

const today = todayInYerevan()

const form = useForm({
    person_id: props.selectedPerson?.id ?? '',
    sales_manager_id: Object.values(props.contactNoteManagerIdsByGym).find(Boolean) ?? props.currentSalesManagerId ?? '',
    membership_plan_id: '',
    membership_discount_ids: [],
    start_date: today,
    end_date: '',
    apply_discount: false,
    discount_type: 'percent',
    discount_value: null,
    is_hdm: props.defaultIsHdm,
    hdm_processed_externally: false,
    notes: '',
    trainer_id: '',
    is_partial_payment: false,
    is_full_payment: true,
    amount: 0,
    stay_debt: false,
    partner_id: '',
    payment_method_id: '',
    card_type_id: '',
    payment_notes: '',
    reminder_scheduled_at: '',
    reminder_recipient_ids: [...props.defaultReminderRecipientIds],
    reminder_title: t('people.reminder_title'),
    reminder_description: '',
})

const reminderModalOpen = ref(false)
const pendingSaleMode = ref('regular')

const planName = plan => {
    return plan?.translations?.find(item => item.locale === currentLocale.value)?.name
        ?? plan?.name
        ?? (plan?.id ? `#${plan.id}` : '-')
}

const selectedPlan = computed(() => props.membershipPlans.find(item => Number(item.id) === Number(form.membership_plan_id)))
const startsOnFirstEntry = computed(() => selectedPlan.value
    && props.membershipStartModes[selectedPlan.value.gym_id] === 'first_entry'
    && ['day', 'month', 'year', 'visit'].includes(selectedPlan.value.duration_type)
    && Number(selectedPlan.value.duration_value) > 0)
const salesManagerGymId = computed(() => Number(
    selectedPlan.value?.gym_id
    ?? Object.keys(props.contactNoteManagerIdsByGym).find(gymId => props.contactNoteManagerIdsByGym[gymId])
    ?? props.contactTransferGymIds[0],
) || null)
const contactNoteManagerId = computed(() => props.contactNoteManagerIdsByGym[salesManagerGymId.value])
const availableSalesManagers = computed(() => salesManagerGymId.value === null
    ? props.salesManagers
    : props.salesManagers.filter(manager => Number(manager.gym_id) === salesManagerGymId.value))
const currentSalesManager = computed(() => props.salesManagers.find(
    manager => Number(manager.id) === Number(props.currentSalesManagerId),
))
const transfersContact = computed(() => props.contactTransferGymIds.some(gymId => Number(gymId) === salesManagerGymId.value))
const requiresContactRecipient = computed(() => Boolean(contactNoteManagerId.value) || transfersContact.value)
const salesManagerRequired = computed(() => !props.salesManagerOptional || requiresContactRecipient.value)

watch([contactNoteManagerId, availableSalesManagers], ([ownerId, managers], [previousOwnerId]) => {
    const selectionAvailable = managers.some(manager => Number(manager.id) === Number(form.sales_manager_id))
    if (ownerId === previousOwnerId && selectionAvailable) return

    form.sales_manager_id = ownerId ?? managers.find(manager => manager.id === currentSalesManager.value?.id)?.id ?? ''
})
const trainerSalaryModeLabel = computed(() => ({
    prepaid: t('sales.prepaid'),
    postpaid: t('sales.postpaid'),
}[selectedPlan.value?.gym?.trainer_salary_mode] ?? '-'))
const matchingCustomerMemberships = computed(() => {
    if (!selectedPlan.value) {
        return []
    }

    return props.customerMemberships.filter(membership => Number(membership.membership_plan_id) === Number(selectedPlan.value.id))
})
const latestMatchingMembershipValidAt = computed(() => {
    if (props.selectedPerson?.type === 'newcomer'
        && selectedPlan.value?.duration_type === 'visit'
        && Number(selectedPlan.value?.visits_limit) === 1) {
        return ''
    }

    return matchingCustomerMemberships.value
        .map(membership => membership.valid_at ? String(membership.valid_at).slice(0, 10) : null)
        .filter(Boolean)
        .sort()
        .at(-1) ?? ''
})
const startDateRestrictionMessage = computed(() => {
    if (startsOnFirstEntry.value) return ''
    if (!latestMatchingMembershipValidAt.value || !form.start_date || form.start_date >= latestMatchingMembershipValidAt.value) {
        return ''
    }

    return t('sales.membership_start_after_existing', { date: formatDate(latestMatchingMembershipValidAt.value) })
})
const selectedPaymentMethod = computed(() => props.paymentMethods.find(item => Number(item.id) === Number(form.payment_method_id)))
const partnerTransfer = computed(() => selectedPaymentMethod.value?.slug === 'transfer' && Boolean(form.partner_id))
const availablePartners = computed(() => selectedPlan.value
    ? props.partners.filter(partner => Number(partner.gym_id) === Number(selectedPlan.value.gym_id))
    : [])

const availableTrainers = computed(() => selectedPlan.value?.trainers ?? [])
const availableCardTypes = computed(() => selectedPaymentMethod.value?.card_types ?? selectedPaymentMethod.value?.cardTypes ?? [])

const formatPerson = person => `${person.name ?? ''} ${person.surname ?? ''}`.trim()
const formatUser = user => `${user.name ?? ''} ${user.surname ?? ''}`.trim()
const discountName = discount => discount?.translations?.find(item => item.locale === currentLocale.value)?.name ?? discount?.name ?? (discount ? `#${discount.id}` : '-')
const paymentMethodName = method => method.translations?.find(item => item.locale === currentLocale.value)?.name ?? method.name ?? method.slug ?? `#${method.id}`
const discountTypeLabel = type => ({
    fixed: t('sales.fixed_amount'),
    percent: t('sales.percent'),
}[type] ?? type)
const planTypeLabel = type => ({
    day: t('sales.daily'),
    month: t('sales.monthly'),
    year: t('sales.yearly'),
    visit: t('sales.by_visits'),
    period: t('membership.period'),
}[type] ?? type ?? '-')
const statusLabel = status => ({
    waiting: t('people.waiting'),
    active: t('membership.active'),
    frozen: t('people.frozen'),
    trainer_frozen: t('trainer_freeze.membership_frozen'),
    expired: t('people.expired'),
    cancelled: t('people.cancelled'),
}[status] ?? status ?? '-')
const formatDate = value => value ? String(value).slice(0, 10) : '-'
const membershipPlanName = membership => planName(membership?.membership_plan)
const membershipValidityDate = membership => membership?.valid_at ?? membership?.end_date
const durationLabel = plan => {
    if (!plan) {
        return '-'
    }

    return plan.duration_value ?? '-'
}

const planPrice = computed(() => Number(selectedPlan.value?.price || 0))
const membershipDiscounts = computed(() => selectedPlan.value?.discounts ?? [])
const calculateDiscountAmount = (type, value, basePrice) => {
    const numericValue = Number(value || 0)
    const numericBasePrice = Number(basePrice || 0)

    if (!type || numericValue <= 0 || numericBasePrice <= 0) {
        return 0
    }

    if (type === 'percent') {
        return Math.min(numericBasePrice * numericValue / 100, numericBasePrice)
    }

    return Math.min(numericValue, numericBasePrice)
}
const selectedMembershipDiscounts = computed(() => {
    return membershipDiscounts.value.filter(discount => form.membership_discount_ids
        .map(id => Number(id))
        .includes(Number(discount.id)))
})
const membershipDiscountRows = computed(() => {
    let price = planPrice.value

    return selectedMembershipDiscounts.value.map(discount => {
        const amount = calculateDiscountAmount(discount.type, discount.value, price)
        price = Math.max(price - amount, 0)

        return {
            discount,
            amount,
        }
    })
})
const membershipDiscountAmount = computed(() => membershipDiscountRows.value.reduce((total, row) => total + row.amount, 0))
const membershipDiscountedPrice = computed(() => Math.max(planPrice.value - membershipDiscountAmount.value, 0))
const manualDiscountAmount = computed(() => {
    if (!form.apply_discount) {
        return 0
    }

    return calculateDiscountAmount(form.discount_type, form.discount_value, membershipDiscountedPrice.value)
})
const discountAmount = computed(() => membershipDiscountAmount.value + manualDiscountAmount.value)
const finalTotal = computed(() => Math.max(planPrice.value - discountAmount.value, 0))
const partialPaymentError = computed(() => {
    if (!form.is_partial_payment) return ''

    const amount = Math.round(Number(form.amount || 0) * 100)
    const total = Math.round(finalTotal.value * 100)

    return amount <= 0 || amount >= total
        ? t('sales.the_partial_payment_must_be_greater_than_zero_and_less_than_the_2')
        : ''
})
const numericPaymentAmount = computed(() => form.is_full_payment ? finalTotal.value : Number(form.amount) || 0)
const remaining = computed(() => Math.max(finalTotal.value - numericPaymentAmount.value, 0))
const calculatedSaleStatus = computed(() => {
    if (numericPaymentAmount.value >= finalTotal.value && finalTotal.value > 0) {
        return t('people.paid')
    }

    if (numericPaymentAmount.value > 0) {
        return t('sales.partial')
    }

    return t('people.unpaid')
})

const addDays = (date, days) => {
    return addDaysToYmd(date, days)
}

const addMonths = (date, months) => {
    return addMonthsToYmd(date, months)
}

const calculateEndDate = () => {
    if (!selectedPlan.value || !form.start_date) {
        form.end_date = ''
        return
    }

    const value = Number(selectedPlan.value.duration_value || 0)

    if (selectedPlan.value.duration_type === 'period') {
        form.end_date = selectedPlan.value.end_date ? String(selectedPlan.value.end_date).slice(0, 10) : ''
        return
    }

    if (selectedPlan.value.duration_type === 'visit'
        && Number(selectedPlan.value.visits_limit) === 1
        && [0, '0'].includes(selectedPlan.value.duration_value)) {
        form.end_date = form.start_date
        return
    }

    if (!value) {
        form.end_date = ''
        return
    }

    if (selectedPlan.value.duration_type === 'day') {
        form.end_date = addDays(form.start_date, value - 1)
    } else if (['month', 'visit'].includes(selectedPlan.value.duration_type)) {
        form.end_date = addDays(addMonths(form.start_date, value), -1)
    } else if (selectedPlan.value.duration_type === 'year') {
        form.end_date = addDays(addMonths(form.start_date, value * 12), -1)
    }
}

watch(() => form.membership_plan_id, () => {
    form.membership_discount_ids = []
    form.apply_discount = false
    form.discount_type = 'percent'
    form.discount_value = null
    form.trainer_id = ''
    calculateEndDate()
})

watch(availableTrainers, (trainers) => {
    if (!trainers.length) {
        form.trainer_id = ''
        return
    }

    if (form.trainer_id && !trainers.some(trainer => Number(trainer.id) === Number(form.trainer_id))) {
        form.trainer_id = ''
    }
})

watch(membershipDiscounts, (discounts) => {
    const availableIds = discounts.map(discount => Number(discount.id))
    form.membership_discount_ids = form.membership_discount_ids
        .map(id => Number(id))
        .filter(id => availableIds.includes(id))
})

const toggleTrainer = trainerId => {
    const id = Number(trainerId)
    form.trainer_id = Number(form.trainer_id) === id ? '' : id
}

const toggleMembershipDiscount = discountId => {
    const id = Number(discountId)
    const selectedIds = form.membership_discount_ids.map(item => Number(item))

    form.membership_discount_ids = selectedIds.includes(id)
        ? selectedIds.filter(item => item !== id)
        : [...selectedIds, id]
}

const membershipDiscountRowAmount = discount => {
    return membershipDiscountRows.value.find(row => Number(row.discount.id) === Number(discount.id))?.amount
        ?? calculateDiscountAmount(discount.type, discount.value, membershipDiscountedPrice.value)
}

watch(() => form.apply_discount, (enabled) => {
    if (!enabled) {
        form.discount_type = 'percent'
        form.discount_value = null
    }
})

watch(() => form.discount_type, () => {
    form.discount_value = null
})

watch(() => form.discount_value, (value) => {
    const discountValue = Number(value) || 0

    if (discountValue < 0) {
        form.discount_value = 0
    }

    if (form.discount_type === 'percent' && discountValue > 100) {
        form.discount_value = 100
    }

    if (form.discount_type !== 'percent' && membershipDiscountedPrice.value > 0 && discountValue > membershipDiscountedPrice.value) {
        form.discount_value = membershipDiscountedPrice.value
    }
})

watch(() => form.start_date, calculateEndDate)

watch(() => form.payment_method_id, () => {
    form.card_type_id = ''
    if (selectedPaymentMethod.value?.slug !== 'transfer') form.partner_id = ''
})

watch(availablePartners, partners => {
    if (form.partner_id && !partners.some(partner => Number(partner.id) === Number(form.partner_id))) form.partner_id = ''
})

watch(partnerTransfer, enabled => {
    if (enabled) {
        form.stay_debt = false
        form.is_partial_payment = false
        form.is_full_payment = true
        form.amount = finalTotal.value
    }
})

watch(() => form.is_full_payment, (enabled) => {
    if (enabled) {
        form.is_partial_payment = false
        form.amount = finalTotal.value
    } else if (!form.is_partial_payment) {
        form.amount = 0
    }
})

watch(() => form.is_partial_payment, (enabled) => {
    if (enabled) {
        form.is_full_payment = false
    } else if (!form.is_full_payment) {
        form.amount = 0
    }
})

watch(finalTotal, (total) => {
    if (form.is_full_payment) {
        form.amount = total
    }

    if (!form.is_partial_payment && form.amount > total) {
        form.amount = total
    }
})

watch(() => form.amount, (value) => {
    const amount = Number(value) || 0

    if (amount < 0) {
        form.amount = 0
    }

    if (!form.is_partial_payment && finalTotal.value > 0 && amount > finalTotal.value) {
        form.amount = finalTotal.value
    }
})

watch(() => form.is_hdm, isHdm => {
    if (!isHdm) {
        form.hdm_processed_externally = false
    }
})

const postSale = async stayDebt => {
    form.clearErrors()
    if (partnerTransfer.value && (stayDebt || form.is_partial_payment || !form.is_full_payment)) {
        form.setError('partner_id', t('partner_sales.full_payment_required'))
        return
    }
    if (!stayDebt && partialPaymentError.value) {
        form.setError('amount', partialPaymentError.value)
        return
    }
    form.processing = true

    const payload = {
        ...form.data(),
        stay_debt: stayDebt,
        ...(stayDebt ? {
            is_full_payment: false,
            is_partial_payment: false,
            amount: 0,
            payment_method_id: null,
            card_type_id: null,
            hdm_processed_externally: false,
        } : {}),
    }

    try {
        const response = await axios.post(route(props.singleVisitOnly ? 'membership_sale.single-visit.store' : 'membership_sale.store', {
            locale: currentLocale.value,
            person: props.selectedPerson?.id,
        }), payload)

        if (response.data.need_print && response.data.print_data) {
            alert.info(t('sales.membership_created_the_fiscal_receipt_is_printing'))
            const printResult = await printHdmReceipt(
                response.data.print_data,
                props.gateway,
                currentLocale.value,
            )

            if (printResult.success) {
                alert.success(t('sales.membership_fiscal_receipt_printed_successfully'))
            } else {
                alert.warning(t('sales.membership_created_receipt_failed', { message: printResult.message }))
            }
        } else if (response.data.print_error) {
            alert.warning(response.data.message)
        } else {
            alert.success(t('sales.membership_created_successfully'))
        }

        router.visit(response.data.redirect)
    } catch (error) {
        if (error.response?.status === 422 && error.response.data?.errors) {
            Object.entries(error.response.data.errors).forEach(([field, messages]) => {
                form.setError(field, Array.isArray(messages) ? messages[0] : messages)
            })

            if (Object.keys(error.response.data.errors).some(key => key.startsWith('reminder_'))) {
                reminderModalOpen.value = true
            }

            return
        }

        alert.error(error.response?.data?.message ?? t('sales.could_not_create_the_membership'))
    } finally {
        form.processing = false
    }
}

const openReminderModal = mode => {
    pendingSaleMode.value = mode
    reminderModalOpen.value = true
}

const confirmReminder = () => {
    form.clearErrors(
        'reminder_scheduled_at',
        'reminder_recipient_ids',
        'reminder_title',
        'reminder_description',
    )

    if (!form.reminder_scheduled_at) {
        form.setError('reminder_scheduled_at', t('people.reminder_time_required'))
    }

    if (!form.reminder_recipient_ids.length) {
        form.setError('reminder_recipient_ids', t('people.recipient_required'))
    }

    if (form.errors.reminder_scheduled_at || form.errors.reminder_recipient_ids) {
        return
    }

    reminderModalOpen.value = false
    postSale(pendingSaleMode.value === 'debt')
}

const submit = () => {
    if (salesManagerRequired.value && !form.sales_manager_id) {
        form.setError('sales_manager_id', t('sales.select_sales_manager'))
        return
    }
    if (partialPaymentError.value) {
        form.setError('amount', partialPaymentError.value)
        return
    }

    if (startDateRestrictionMessage.value) {
        form.setError('start_date', startDateRestrictionMessage.value)
        return
    }

    if (remaining.value > 0) {
        openReminderModal('regular')
        return
    }

    postSale(false)
}

const submitDebt = () => {
    if (salesManagerRequired.value && !form.sales_manager_id) {
        form.setError('sales_manager_id', t('sales.select_sales_manager'))
        return
    }
    if (startDateRestrictionMessage.value) {
        form.setError('start_date', startDateRestrictionMessage.value)
        return
    }

    openReminderModal('debt')
}
</script>

<template>
    <Head :title="t('sales.new_membership_sale')" />

    <Index>
        <template #header>
            <h2 class="text-xl font-semibold">
                {{ t('sales.new_membership_sale') }}
            </h2>
        </template>

        <div class="card">
            <form
                class="card-body"
                @submit.prevent="submit"
            >
                <div class="row">
                    <div class="col-md-6 mb-4">
                        <InputLabel :value="t('sales.client')" />
                        <input
                            class="form-control"
                            :value="props.selectedPerson ? formatPerson(props.selectedPerson) : ''"
                            readonly
                        />
                        <InputError :message="form.errors.person_id" />
                    </div>

                    <div class="col-md-6 mb-4">
                        <InputLabel :value="t('people.membership')" />
                        <select
                            v-model="form.membership_plan_id"
                            class="form-select"
                        >
                            <option value="" disabled>
                                {{ t('sales.select_membership') }}
                            </option>
                            <option
                                v-for="plan in membershipPlans"
                                :key="plan.id"
                                :value="plan.id"
                            >
                                {{ planName(plan) }}
                            </option>
                        </select>
                        <p v-if="!membershipPlans.length" class="form-text mb-0">
                            {{ t('sales.no_memberships_available') }}
                        </p>
                        <InputError :message="form.errors.membership_plan_id" />
                    </div>
                    <div class="col-md-6 mb-4">
                        <InputLabel :value="t(requiresContactRecipient ? 'contact_notes.sales_manager' : 'sales.sales_manager') + (salesManagerRequired ? ' *' : '')" />
                        <select v-model="form.sales_manager_id" class="form-select" :required="salesManagerRequired">
                            <option value="" :disabled="salesManagerRequired">
                                {{ t(requiresContactRecipient ? 'sales.select_commission_recipient' : 'sales.select_sales_manager') }}
                            </option>
                            <option v-for="manager in availableSalesManagers" :key="manager.id" :value="manager.id">
                                {{ formatUser(manager) }}
                            </option>
                        </select>
                        <div v-if="transfersContact" class="form-text">{{ t('sales.contact_note_transfer') }}</div>
                        <div v-else-if="contactNoteManagerId" class="form-text">{{ t('sales.contact_note_manager_commission') }}</div>
                        <div v-if="contactNoteManagerId && currentSalesManager" class="form-text">
                            {{ t('sales.current_sales_manager') }}: {{ formatUser(currentSalesManager) }}
                        </div>
                        <InputError :message="form.errors.sales_manager_id" />
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-4">
                        <InputLabel :value="t('membership.price')" />
                        <input
                            class="form-control"
                            :value="selectedPlan?.price ?? ''"
                            readonly
                        />
                    </div>

                    <div v-if="!startsOnFirstEntry" class="col-md-4 mb-4">
                        <InputLabel :value="t('membership.start')" />
                        <input
                            v-model="form.start_date"
                            type="date"
                            class="form-control"
                            :min="latestMatchingMembershipValidAt || undefined"
                        />
                        <div
                            v-if="startDateRestrictionMessage"
                            class="form-text text-danger"
                        >
                            {{ startDateRestrictionMessage }}
                        </div>
                        <InputError :message="form.errors.start_date" />
                    </div>

                    <div v-if="!startsOnFirstEntry" class="col-md-4 mb-4">
                        <InputLabel :value="t('membership.end')" />
                        <input
                            v-model="form.end_date"
                            type="date"
                            class="form-control"
                            readonly
                            disabled
                        />
                        <InputError :message="form.errors.end_date" />
                    </div>
                    <div v-if="startsOnFirstEntry" class="col-md-8 mb-4">
                        <div class="alert alert-info mb-0">{{ t('ui.first_entry_start_help') }}</div>
                    </div>
                </div>

                <div
                    v-if="selectedPlan"
                    class="border rounded p-4 mb-4"
                >
                    <h5 class="mb-4">
                        {{ t('sales.selected_membership_details') }}
                    </h5>

                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <span class="text-muted d-block">{{ t('people.type') }}</span>
                            <strong>{{ planTypeLabel(selectedPlan.duration_type) }}</strong>
                        </div>
                        <div class="col-md-4 mb-3">
                            <span class="text-muted d-block">{{ t('membership.month_count') }}</span>
                            <strong>{{ durationLabel(selectedPlan) }}</strong>
                        </div>
                        <div
                            v-if="selectedPlan.visits_limit"
                            class="col-md-4 mb-3"
                        >
                            <span class="text-muted d-block">{{ t('sales.number_of_visits') }}</span>
                            <strong>{{ selectedPlan.visits_limit }}</strong>
                        </div>
                        <div
                            v-if="selectedPlan.guest_limit"
                            class="col-md-4 mb-3"
                        >
                            <span class="text-muted d-block">{{ t('membership.guest_count') }}</span>
                            <strong>{{ selectedPlan.guest_limit }}</strong>
                        </div>
                        <div
                            v-if="selectedPlan.freeze_limit"
                            class="col-md-4 mb-3"
                        >
                            <span class="text-muted d-block">{{ t('membership.freeze_count') }}</span>
                            <strong>{{ selectedPlan.freeze_limit }}</strong>
                        </div>
                        <div
                            v-if="selectedPlan.freeze_days_limit !== null && selectedPlan.freeze_days_limit !== undefined"
                            class="col-md-4 mb-3"
                        >
                            <span class="text-muted d-block">{{ t('sales.allowed_freeze_days') }}</span>
                            <strong>{{ selectedPlan.freeze_days_limit }}</strong>
                        </div>
                        <div class="col-md-4 mb-3">
                            <span class="text-muted d-block">{{ t('sales.trainer_salary_calculation') }}</span>
                            <strong>{{ trainerSalaryModeLabel }}</strong>
                        </div>
                    </div>
                </div>

                <div
                    v-if="matchingCustomerMemberships.length"
                    class="border rounded p-4 mb-4"
                >
                    <h5 class="mb-4">
                        {{ t('sales.client_s_current_memberships') }}
                    </h5>

                    <div class="row">
                        <div
                            v-for="membershipItem in matchingCustomerMemberships"
                            :key="membershipItem.id"
                            class="col-md-6 col-xl-4 mb-3"
                        >
                            <div class="border rounded p-3 h-100 bg-light">
                                <div class="fw-bold mb-2">
                                    {{ membershipPlanName(membershipItem) }}
                                </div>
                                <div class="small d-flex justify-content-between mb-1">
                                    <span class="text-muted">{{ t('membership.status') }}</span>
                                    <span>{{ statusLabel(membershipItem.status) }}</span>
                                </div>
                                <div class="small d-flex justify-content-between mb-1">
                                    <span class="text-muted">{{ t('membership.start') }}</span>
                                    <span>{{ formatDate(membershipItem.start_date) }}</span>
                                </div>
                                <div class="small d-flex justify-content-between mb-1">
                                    <span class="text-muted">{{ t('sales.end_valid_until') }}</span>
                                    <span>{{ formatDate(membershipValidityDate(membershipItem)) }}</span>
                                </div>
                                <div
                                    v-if="membershipItem.visits_left !== null"
                                    class="small d-flex justify-content-between mb-1"
                                >
                                    <span class="text-muted">{{ t('sales.remaining_visits') }}</span>
                                    <span>{{ membershipItem.visits_left }}</span>
                                </div>
                                <div class="small d-flex justify-content-between mb-1">
                                    <span class="text-muted">{{ t('sales.remaining_guests') }}</span>
                                    <span>{{ membershipItem.guest_left ?? 0 }}</span>
                                </div>
                                <div class="small d-flex justify-content-between">
                                    <span class="text-muted">{{ t('sales.remaining_freezes') }}</span>
                                    <span>{{ membershipItem.freeze_left ?? 0 }}</span>
                                </div>
                                <div
                                    v-if="membershipItem.freeze_days_left !== null"
                                    class="small d-flex justify-content-between mt-1"
                                >
                                    <span class="text-muted">{{ t('sales.remaining_freeze_days') }}</span>
                                    <span>{{ membershipItem.freeze_days_left }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div
                    v-if="selectedPlan"
                    class="row"
                >
                    <div class="col-12 mb-4">
                        <InputLabel :value="t('people.trainer')" />
                        <div
                            v-if="availableTrainers.length"
                            class="trainer-grid mt-2"
                        >
                            <div
                                v-for="trainer in availableTrainers"
                                :key="trainer.id"
                                class="trainer-card"
                                :class="{ selected: Number(form.trainer_id) === Number(trainer.id) }"
                                @click="toggleTrainer(trainer.id)"
                            >
                                <i class="ti tabler-user fs-2 mb-2 text-primary"></i>
                                <div class="fw-bold text-center">
                                    {{ formatUser(trainer) }}
                                </div>
                                <small class="text-muted">
                                    {{ trainer.phone ?? trainer.email ?? "" }}
                                </small>
                            </div>
                        </div>
                        <InputError :message="form.errors.trainer_id" />
                        <div
                            v-if="!availableTrainers.length"
                            class="small text-muted mt-1"
                        >
                            {{ t('sales.without_trainer') }}
                        </div>
                    </div>
                </div>

                <div class="border rounded p-4 mb-4">
                    <div
                        v-if="membershipCan('discount') && membershipDiscounts.length"
                        class="discount-grid mb-4"
                    >
                        <div
                            v-for="discount in membershipDiscounts"
                            :key="discount.id"
                            class="discount-card"
                            :class="{ selected: form.membership_discount_ids.map(id => Number(id)).includes(Number(discount.id)) }"
                            @click="toggleMembershipDiscount(discount.id)"
                        >
                            <i class="ti tabler-discount fs-2 mb-2 text-primary"></i>
                            <div class="fw-bold text-center mb-2">
                                {{ discountName(discount) }}
                            </div>
                            <div class="d-flex justify-content-between mb-2 w-100">
                                <span>{{ t('people.type') }}</span>
                                <span>{{ discountTypeLabel(discount.type) }}</span>
                            </div>
                            <div class="d-flex justify-content-between mb-2 w-100">
                                <span>{{ t('membership.cost') }}</span>
                                <span>{{ discount.value }}</span>
                            </div>
                            <div class="d-flex justify-content-between w-100">
                                <span>{{ t('sales.calculated_discount') }}</span>
                                <strong>{{ membershipDiscountRowAmount(discount).toFixed(2) }}</strong>
                            </div>
                        </div>
                    </div>
                    <div v-if="membershipCan('discount') && membershipDiscounts.length">
                        <div class="alert alert-info mb-4">
                            <div class="d-flex justify-content-between mb-2">
                                <span>{{ t('sales.selected_membership_discounts') }}</span>
                                <strong>{{ membershipDiscountAmount.toFixed(2) }}</strong>
                            </div>
                            <div class="d-flex justify-content-between">
                                <span>{{ t('sales.discounted_price') }}</span>
                                <strong>{{ membershipDiscountedPrice.toFixed(2) }}</strong>
                            </div>
                        </div>
                    </div>
                    <div
                        v-else
                        class="alert alert-secondary mb-4"
                    >
                        {{ t('sales.no_discount_is_attached_to_this_membership') }}
                    </div>

                    <div class="mb-0">
                        <InputLabel :value="t('sales.discount')" />
                        <label class="form-check mt-2">
                            <input
                                v-model="form.apply_discount"
                                :disabled="!membershipCan('discount')"
                                type="checkbox"
                                class="form-check-input"
                            />
                            <span class="form-check-label">
                                {{ t('sales.apply_discount') }}
                            </span>
                        </label>
                        <InputError :message="form.errors.apply_discount" />
                    </div>

                    <div
                        v-if="form.apply_discount"
                        class="mt-4"
                    >
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <InputLabel :value="t('sales.discount_type')" />
                                <select
                                    v-model="form.discount_type"
                                    class="form-select"
                                >
                                    <option
                                        v-for="type in ['percent']"
                                        :key="type"
                                        :value="type"
                                    >
                                        {{ discountTypeLabel(type) }}
                                    </option>
                                </select>
                                <InputError :message="form.errors.discount_type" />
                            </div>

                            <div class="col-md-6 mb-3">
                                <InputLabel :value="t('sales.discount_value')" />
                                <input
                                    v-model="form.discount_value"
                                    type="number"
                                    step="0.00000001"
                                    min="0"
                                    :max="form.discount_type === 'percent' ? 100 : membershipDiscountedPrice"
                                    class="form-control"
                                    :placeholder="form.discount_type === 'percent' ? t('sales.e_g_10') : t('sales.e_g_5000')"
                                />
                                <InputError :message="form.errors.discount_value" />
                            </div>
                        </div>

                        <div class="alert alert-info mb-0">
                            <div class="d-flex justify-content-between">
                                <span>{{ t('sales.manually_entered_discount') }}</span>
                                <strong>{{ manualDiscountAmount.toFixed(2) }}</strong>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-lg-6 mb-4">
                        <div class="border rounded p-4 h-100">
                            <h5 class="mb-4">
                                {{ t('people.payment') }}
                            </h5>

                            <div class="d-flex gap-4 mb-3">
                                <label class="form-check">
                                    <input
                                        v-model="form.is_full_payment"
                                        :disabled="partnerTransfer"
                                        type="checkbox"
                                        class="form-check-input"
                                    />
                                    <span class="form-check-label">{{ t('sales.full_payment') }}</span>
                                </label>
                                <label class="form-check">
                                    <input
                                        v-model="form.is_partial_payment"
                                        :disabled="partnerTransfer"
                                        type="checkbox"
                                        class="form-check-input"
                                    />
                                    <span class="form-check-label">{{ t('sales.partial_payment') }}</span>
                                </label>
                            </div>
                            <InputError :message="form.errors.is_full_payment" />
                            <InputError :message="form.errors.is_partial_payment" />

                            <div class="mb-3">
                                <InputLabel :value="t('people.payment_method')" />
                                <select
                                    v-model="form.payment_method_id"
                                    class="form-select"
                                >
                                    <option value="">
                                        {{ t('sales.select_payment_method') }}
                                    </option>
                                    <option
                                        v-for="method in paymentMethods"
                                        :key="method.id"
                                        :value="method.id"
                                    >
                                        {{ paymentMethodName(method) }}
                                    </option>
                                </select>
                                <InputError :message="form.errors.payment_method_id" />
                            </div>

                            <div v-if="selectedPaymentMethod?.slug === 'transfer'" class="mb-3">
                                <InputLabel :value="t('partner_sales.optional_partner')" />
                                <select v-model="form.partner_id" class="form-select">
                                    <option value="">{{ t('partner_sales.select_partner') }}</option>
                                    <option v-for="partner in availablePartners" :key="partner.id" :value="partner.id">{{ partner.name }}</option>
                                </select>
                                <InputError :message="form.errors.partner_id" />
                                <small v-if="partnerTransfer" class="text-muted d-block mt-1">{{ t('partner_sales.full_payment_required') }}</small>
                            </div>

                            <div
                                v-if="selectedPaymentMethod?.slug === 'card'"
                                class="mb-3"
                            >
                                <InputLabel :value="t('sales.card_type')" />
                                <select
                                    v-model="form.card_type_id"
                                    class="form-select"
                                >
                                    <option value="">
                                        {{ t('sales.select_card_type') }}
                                    </option>
                                    <option
                                        v-for="cardType in availableCardTypes"
                                        :key="cardType.id"
                                        :value="cardType.id"
                                    >
                                        {{ cardType.name ?? cardType.slug ?? `#${cardType.id}` }}
                                    </option>
                                </select>
                                <InputError :message="form.errors.card_type_id" />
                            </div>

                            <div
                                v-if="form.is_partial_payment"
                                class="mb-3"
                            >
                                <InputLabel :value="t('sales.paid_amount')" />
                                <input
                                    v-model="form.amount"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    class="form-control"
                                />
                                <InputError :message="partialPaymentError || form.errors.amount" />
                            </div>

                            <div class="mb-3">
                                <InputLabel :value="t('sales.payment_notes')" />
                                <textarea
                                    v-model="form.payment_notes"
                                    class="form-control"
                                    rows="2"
                                />
                                <InputError :message="form.errors.payment_notes" />
                            </div>

                            <div class="mb-0">
                                <InputLabel :value="t('sales.fiscal_receipt_2')" />
                                <label class="form-check mt-2">
                                    <input
                                        v-model="form.is_hdm"
                                        type="checkbox"
                                        class="form-check-input"
                                        disabled
                                    />
                                    <span class="form-check-label">
                                        {{ t('sales.fiscal_receipt_3') }}
                                    </span>
                                </label>
                                <InputError :message="form.errors.is_hdm" />
                                <div v-if="form.is_hdm" class="mt-3 ms-4">
                                    <label class="form-check">
                                        <input
                                            v-model="form.hdm_processed_externally"
                                            type="checkbox"
                                            class="form-check-input"
                                        />
                                        <span class="form-check-label">
                                            {{ t('sales.payment_already_fiscalized_externally') }}
                                        </span>
                                    </label>
                                    <small class="text-muted d-block mt-1">
                                        {{ t('sales.payment_already_fiscalized_externally_help') }}
                                    </small>
                                    <InputError :message="form.errors.hdm_processed_externally" />
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-6 mb-4">
                        <div class="border rounded p-4 h-100">
                            <h5 class="mb-4">
                                {{ t('sales.price_calculation') }}
                            </h5>

                            <div class="d-flex justify-content-between mb-2">
                                <span>{{ t('sales.membership_price') }}</span>
                                <span>{{ planPrice.toFixed(2) }}</span>
                            </div>

                            <div class="d-flex justify-content-between mb-2 text-danger">
                                <span>{{ t('sales.membership_discount') }}</span>
                                <span>- {{ membershipDiscountAmount.toFixed(2) }}</span>
                            </div>

                            <div class="d-flex justify-content-between mb-2">
                                <span>{{ t('sales.discounted_price') }}</span>
                                <span>{{ membershipDiscountedPrice.toFixed(2) }}</span>
                            </div>

                            <div class="d-flex justify-content-between mb-2 text-danger">
                                <span>{{ t('sales.manual_discount') }}</span>
                                <span>- {{ manualDiscountAmount.toFixed(2) }}</span>
                            </div>

                            <div class="d-flex justify-content-between mb-2 text-danger">
                                <span>{{ t('sales.total_discount') }}</span>
                                <span>- {{ discountAmount.toFixed(2) }}</span>
                            </div>

                            <hr>

                            <div class="d-flex justify-content-between fw-bold mb-2">
                                <span>{{ t('sales.final_price') }}</span>
                                <span class="text-primary">{{ finalTotal.toFixed(2) }}</span>
                            </div>

                            <div class="d-flex justify-content-between mb-2">
                                <span>{{ t('people.paid') }}</span>
                                <span class="text-success">- {{ numericPaymentAmount.toFixed(2) }}</span>
                            </div>

                            <div class="alert alert-success mt-3 mb-3 py-3">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="fw-bold">{{ t('sales.balance') }}</span>
                                    <span class="fw-bold fs-4">{{ remaining.toFixed(2) }}</span>
                                </div>
                            </div>

                            <div class="small text-muted d-flex justify-content-between">
                                <span>{{ t('sales.sale_status') }}</span>
                                <span>{{ calculatedSaleStatus }}</span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="mb-4">
                    <InputLabel :value="t('people.notes')" />
                    <textarea
                        v-model="form.notes"
                        class="form-control"
                        rows="3"
                    />
                    <InputError :message="form.errors.notes" />
                </div>

                <div class="pt-6 d-flex justify-content-end gap-2">
                    <button
                        type="button"
                        class="btn btn-label-warning"
                        :disabled="form.processing || partnerTransfer || !membershipPlans.length"
                        @click="submitDebt"
                    >
                        {{ t('sales.leave_a_debt') }}
                    </button>
                    <PrimaryButton v-if="membershipCan('pay')" :disabled="form.processing || !membershipPlans.length">
                        {{ t('membership.save') }}
                    </PrimaryButton>
                </div>
            </form>
        </div>

        <PaymentReminderModal
            v-model:scheduled-at="form.reminder_scheduled_at"
            v-model:recipient-ids="form.reminder_recipient_ids"
            v-model:title="form.reminder_title"
            v-model:description="form.reminder_description"
            :show="reminderModalOpen"
            :person-name="props.selectedPerson ? formatPerson(props.selectedPerson) : ''"
            :debt-amount="pendingSaleMode === 'debt' ? finalTotal : remaining"
            :users="reminderUsers"
            :errors="form.errors"
            :processing="form.processing"
            :confirm-text="t('sales.schedule_and_save_sale')"
            @close="reminderModalOpen = false"
            @confirm="confirmReminder"
        />
    </Index>
</template>

<style scoped>
.trainer-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
    gap: 12px;
}

.trainer-card {
    cursor: pointer;
    border-radius: 12px;
    transition: 0.2s;
    border: 1px solid #e6e9ef;
    min-height: 120px;
    padding: 12px;
    display: flex;
    flex-direction: column;
    justify-content: center;
    align-items: center;
}

.trainer-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 8px 18px rgba(0, 0, 0, 0.08);
}

.trainer-card.selected {
    border: 2px solid #0d9394;
    background: rgba(13, 147, 148, 0.08);
}

.discount-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
    gap: 12px;
}

.discount-card {
    cursor: pointer;
    border-radius: 12px;
    transition: 0.2s;
    border: 1px solid #e6e9ef;
    min-height: 150px;
    padding: 14px;
    display: flex;
    flex-direction: column;
    justify-content: center;
    align-items: center;
    background: #fff;
}

.discount-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 8px 18px rgba(0, 0, 0, 0.08);
}

.discount-card.selected {
    border: 2px solid #0d9394;
    background: rgba(13, 147, 148, 0.08);
}

</style>
