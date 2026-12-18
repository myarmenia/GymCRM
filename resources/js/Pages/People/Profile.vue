<script setup>
import { useMembershipAccess } from '@/composables/useMembershipAccess'
import Pagination from '@/Components/Pagination.vue';
import { computed, nextTick, ref } from 'vue'
import Index from '@/Layouts/Index.vue'
import PaymentReminderModal from '@/Components/PaymentReminderModal.vue'
import PersonContactNotes from './PersonContactNotes.vue'
import { translate } from '/resources/js/trans'
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3'
import { formatDateTimeInYerevan, todayInYerevan } from '@/utils/yerevanDate'

const page = usePage()
const membershipCan = useMembershipAccess()
const t = (key, replacements = {}) => translate(page.props.translations, `app.people.${key}`, replacements)
const canViewServices = computed(() => page.props.visitorServiceCapabilities?.view ?? true)
const serviceT = key => translate(page.props.translations, `app.visitor_services.${key}`)
const serviceUsageLabel = sale => {
    if (sale.pricing_type === 'minute' || (sale.pricing_type == null && sale.duration_minutes != null && sale.visits_limit == null)) {
        const minutes = Number(sale.duration_minutes ?? 0)
        return `${minutes} / ${minutes * Number(sale.visits_used ?? 0)} ${serviceT('minutes').toLowerCase()}`
    }
    return `${sale.visits_limit ?? t('unlimited')} / ${sale.visits_used ?? 0}`
}
const currentLocale = computed(() => page.props.lang ?? page.props.locale ?? 'hy')
const isFounder = computed(() =>
    page.props.auth?.user?.roles?.some(role => role.name === 'founder'),
)

const props = defineProps({
    person: Object,
    profileGyms: { type: Array, default: () => [] },
    selectedGymId: Number,
    blockInfo: { type: Object, default: () => ({}) },
    membershipHistory: Object,
    paymentHistory: Object,
    serviceHistory: Object,
    contactNotes: { type: Object, required: true },
    canAddContactNote: { type: Boolean, default: false },
    contactNoteRequiresSalesManager: { type: Boolean, default: false },
    contactNoteSalesManagers: { type: Array, default: () => [] },
    entryCode: {
        type: Object,
        default: null,
    },
    visitStats: {
        type: Object,
        default: () => ({ total: 0, thisMonth: 0, lastVisitAt: null }),
    },
    reminderUsers: {
        type: Array,
        default: () => [],
    },
    defaultReminderRecipientIds: {
        type: Array,
        default: () => [],
    },
})

const selectGym = event => router.get(route('person.profile', { locale: currentLocale.value, id: props.person.id }), { gym_id: event.target.value })

const activeTab = ref('memberships')
const membershipsSection = ref(null)
const scrollToMemberships = async event => {
    event.preventDefault()
    activeTab.value = 'memberships'
    await nextTick()
    membershipsSection.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}
const reminderModalOpen = ref(false)
const selectedReminderMembership = ref(null)
const reminderForm = useForm({
    reminder_scheduled_at: '',
    reminder_recipient_ids: [...props.defaultReminderRecipientIds],
    reminder_title: t('reminder_title'),
    reminder_description: '',
})

const memberships = computed(() => props.person?.memberships ?? [])
const sales = computed(() => props.person?.membership_sales ?? [])
const transactions = computed(() => sales.value.flatMap(sale => (sale.payments ?? []).map(payment => ({
    ...payment,
    membership_sale: sale,
}))))

const visibleMemberships = computed(() => {
    const byId = new Map(memberships.value.map(membership => [membership.id, membership]));
    return props.membershipHistory.data.map(({ id }) => byId.get(id)).filter(Boolean);
});
const visibleTransactions = computed(() => {
    const byId = new Map(transactions.value.map(payment => [payment.id, payment]));
    return props.paymentHistory.data.map(({ id }) => byId.get(id)).filter(Boolean);
});

const translatedName = item => item?.translations?.find(translation => translation.locale === currentLocale.value)?.name
    ?? item?.name
    ?? item?.slug
    ?? (item?.id ? `#${item.id}` : '-')

const fullName = person => `${person?.name ?? ''} ${person?.surname ?? ''}`.trim() || '-'
const formatDate = value => value ? String(value).slice(0, 10) : '-'
const formatAmount = value => Number(value || 0).toFixed(2)

const personTypeLabel = type => ({
    visitor: t('visitor'),
    guest: t('guest'),
    newcomer: t('newcomer'),
}[type] ?? type ?? '-')

const genderLabel = gender => ({
    male: t('male'),
    female: t('female'),
}[gender] ?? gender ?? '-')

const personStatusKey = computed(() => {
    if (props.person?.is_blocked) {
        return 'blocked'
    }

    return props.person?.deleted_at || props.person?.mobile_deleted ? 'inactive' : 'active'
})
const personStatusLabel = computed(() => t(personStatusKey.value))
const personStatusClass = computed(() => ({
    active: 'bg-label-success',
    inactive: 'bg-label-secondary',
    blocked: 'bg-label-danger',
}[personStatusKey.value]))
const entryCodeIsActive = computed(() => props.entryCode?.status === true || Number(props.entryCode?.status) === 1)
const entryCodeStatusLabel = computed(() => props.entryCode
    ? (entryCodeIsActive.value ? t('active') : t('inactive'))
    : '-')

const membershipStatusLabel = status => ({
    waiting: t('waiting'),
    active: t('active'),
    frozen: t('frozen'),
    trainer_frozen: translate(page.props.translations, 'app.trainer_freeze.membership_frozen'),
    expired: t('expired'),
    deleted: t('deleted'),
    cancelled: t('cancelled'),
}[status] ?? status ?? '-')

const membershipStatusClass = status => ({
    waiting: 'bg-label-info',
    active: 'bg-label-success',
    frozen: 'bg-label-warning',
    trainer_frozen: 'bg-label-info',
    expired: 'bg-label-secondary',
    deleted: 'bg-label-secondary',
    cancelled: 'bg-label-danger',
}[status] ?? 'bg-label-secondary')

const transactionTypeLabel = type => ({
    payment: t('payment'),
    refund: t('refund'),
}[type] ?? type ?? '-')

const paymentStatusLabel = status => ({
    unpaid: t('unpaid'),
    pending: t('waiting'),
    paid: t('paid'),
    cancelled: t('cancelled'),
}[status] ?? status ?? '-')

const trainerName = trainer => trainer ? fullName(trainer) : '-'
const guestName = guestRecord => fullName(guestRecord?.guest)
const membershipPlanName = membership => translatedName(membership?.membership_plan)
const membershipVisitsUsageLabel = membership => {
    const durationType = membership?.membership_plan?.duration_type

    if ((durationType && durationType !== 'visit') || membership?.visits_left == null) {
        return t('unlimited')
    }

    return t('visits_left_used', {
        left: membership.visits_left,
        used: membership.visits_used ?? 0,
    })
}
const salePlanName = sale => translatedName(sale?.membership_plan)
const trainerStatusLabel = trainer => trainer?.status ? t('active') : t('not_specified')
const trainerRoleNames = trainer => {
    const roles = trainer?.roles ?? []

    if (!roles.length) {
        return '-'
    }

    return roles.map(role => role.name ?? role.title ?? `#${role.id}`).join(', ')
}
const membershipSaleId = membership => membership?.membership_sale_id ?? membership?.membership_sale?.id
const dateValue = value => value ? String(value).slice(0, 10) : null
const isMembershipCurrentlyValid = membership => {
    const today = todayInYerevan()
    const startDate = dateValue(membership?.start_date)
    const validAt = dateValue(membership?.valid_at)
    const endDate = dateValue(membership?.end_date)

    if (startDate && startDate > today) {
        return false
    }

    if (validAt && validAt < today) {
        return false
    }

    if (endDate && endDate < today) {
        return false
    }

    return true
}
const canFreezeMembership = membership => {
    return membershipCan('freeze', !isFounder.value)
        && (membership?.gym?.setting?.membership_start_mode !== 'first_entry' || membership?.status === 'active')
        && Boolean(membershipSaleId(membership))
        && Number(membership?.freeze_left || 0) > 0
        && (membership?.freeze_days_left == null || Number(membership.freeze_days_left) >= 7)
        && ['waiting', 'active', 'frozen', 'trainer_frozen'].includes(membership?.status)
        && (!membership?.valid_at || dateValue(membership.valid_at) >= todayInYerevan())
}
const canAddGuest = membership => {
    return membershipCan('update', !isFounder.value)
        && Boolean(membershipSaleId(membership))
        && membership?.status === 'active'
        && isMembershipCurrentlyValid(membership)
}
const saleForMembership = membership => membership?.membership_sale
    ?? sales.value.find(sale => Number(sale.id) === Number(membershipSaleId(membership)))
const salePaidAmount = sale => (sale?.payments ?? [])
    .filter(payment => payment.type === 'payment' && payment.status === 'paid')
    .reduce((total, payment) => total + Number(payment.amount || 0), 0)
const saleRefundedAmount = sale => (sale?.payments ?? [])
    .filter(payment => payment.type === 'refund' && payment.status === 'paid')
    .reduce((total, payment) => total + Number(payment.amount || 0), 0)
const saleNetPaidAmount = sale => Math.max(salePaidAmount(sale) - saleRefundedAmount(sale), 0)
const saleDebtAmount = sale => Math.max(Number(sale?.final_price || 0) - saleNetPaidAmount(sale), 0)
const membershipPaymentStatus = membership => {
    const sale = saleForMembership(membership)

    if (!sale) {
        return 'unpaid'
    }

    if (sale.payment_status === 'paid' || saleDebtAmount(sale) <= 0) {
        return 'paid'
    }

    if (sale.payment_status === 'partial' || saleNetPaidAmount(sale) > 0) {
        return 'partial'
    }

    return 'unpaid'
}
const membershipPaymentStatusLabel = membership => ({
    paid: t('paid'),
    partial: t('partial_paid'),
    unpaid: t('unpaid'),
}[membershipPaymentStatus(membership)] ?? '-')
const membershipPaymentStatusClass = membership => ({
    paid: 'bg-label-success',
    partial: 'bg-label-warning',
    unpaid: 'bg-label-danger',
}[membershipPaymentStatus(membership)] ?? 'bg-label-secondary')
const membershipHasDebt = membership => saleDebtAmount(saleForMembership(membership)) > 0
const selectedReminderDebt = computed(() => saleDebtAmount(saleForMembership(selectedReminderMembership.value)))

const openPaymentReminder = membership => {
    if (isFounder.value) {
        return
    }

    selectedReminderMembership.value = membership
    reminderForm.clearErrors()
    reminderForm.reminder_scheduled_at = ''
    reminderForm.reminder_recipient_ids = [...props.defaultReminderRecipientIds]
    reminderForm.reminder_title = t('reminder_title')
    reminderForm.reminder_description = ''
    reminderModalOpen.value = true
}

const closePaymentReminder = () => {
    reminderModalOpen.value = false
}

const submitPaymentReminder = () => {
    if (isFounder.value) {
        return
    }

    reminderForm.clearErrors()

    if (!reminderForm.reminder_scheduled_at) {
        reminderForm.setError('reminder_scheduled_at', t('reminder_time_required'))
    }

    if (!reminderForm.reminder_recipient_ids.length) {
        reminderForm.setError('reminder_recipient_ids', t('recipient_required'))
    }

    if (reminderForm.errors.reminder_scheduled_at || reminderForm.errors.reminder_recipient_ids) {
        return
    }

    reminderForm.post(route('membership_sale.reminders.store', {
        locale: currentLocale.value,
        id: membershipSaleId(selectedReminderMembership.value),
    }), {
        preserveScroll: true,
        onSuccess: () => {
            reminderModalOpen.value = false
            selectedReminderMembership.value = null
        },
    })
}

const paidAmount = computed(() => transactions.value
    .filter(payment => payment.type === 'payment' && payment.status === 'paid')
    .reduce((total, payment) => total + Number(payment.amount || 0), 0))

const refundedAmount = computed(() => transactions.value
    .filter(payment => payment.type === 'refund' && payment.status === 'paid')
    .reduce((total, payment) => total + Number(payment.amount || 0), 0))

const netPaidAmount = computed(() => Math.max(paidAmount.value - refundedAmount.value, 0))
const finalPriceTotal = computed(() => sales.value.reduce((total, sale) => total + Number(sale.final_price || 0), 0))
const totalDebt = computed(() => Math.max(finalPriceTotal.value - netPaidAmount.value, 0))
const refundDueAmount = computed(() => sales.value.reduce((total, sale) => {
    const salePayments = sale.payments ?? []
    const salePaidAmount = salePayments
        .filter(payment => payment.type === 'payment' && payment.status === 'paid')
        .reduce((sum, payment) => sum + Number(payment.amount || 0), 0)
    const saleRefundedAmount = salePayments
        .filter(payment => payment.type === 'refund' && payment.status === 'paid')
        .reduce((sum, payment) => sum + Number(payment.amount || 0), 0)
    const membership = memberships.value.find(item => Number(item.membership_sale_id) === Number(sale.id))
    const refundObligation = membership?.status === 'cancelled'
        ? salePaidAmount
        : Math.max(salePaidAmount - Number(sale.final_price || 0), 0)

    return total + Math.max(refundObligation - saleRefundedAmount, 0)
}, 0))
const activeMembershipCount = computed(() => memberships.value.filter(membership => membership.status === 'active').length)

const initials = computed(() => {
    const first = props.person?.name?.[0] ?? ''
    const last = props.person?.surname?.[0] ?? ''

    return `${first}${last}`.toUpperCase() || '#'
})

const visitStats = computed(() => [
    { label: t('visits'), value: props.visitStats.total ?? 0, icon: 'tabler-walk', className: 'bg-label-primary' },
    { label: t('this_month'), value: props.visitStats.thisMonth ?? 0, icon: 'tabler-calendar-stats', className: 'bg-label-info' },
    { label: t('last_visit'), value: formatDateTimeInYerevan(props.visitStats.lastVisitAt), icon: 'tabler-clock', className: 'bg-label-warning' },
    { label: t('active_memberships'), value: activeMembershipCount.value, icon: 'tabler-id-badge-2', className: 'bg-label-success', target: 'memberships' },
])

const primaryInfoItems = computed(() => [
    { label: t('name'), value: props.person?.name || '-', icon: 'tabler-user' },
    { label: t('surname'), value: props.person?.surname || '-', icon: 'tabler-user' },
    { label: t('phone_number'), value: props.person?.phone || '-', icon: 'tabler-phone' },
    { label: t('email_alt'), value: props.person?.email || '-', icon: 'tabler-mail' },
    { label: t('entry_code'), value: props.entryCode?.token || '-', icon: 'tabler-key' },
    { label: t('entry_code_status'), value: entryCodeStatusLabel.value, icon: 'tabler-key-off' },
])
const secondaryInfoItems = computed(() => [
    { label: t('type'), value: personTypeLabel(props.person?.type), icon: 'tabler-users' },
    { label: t('status'), value: personStatusLabel.value, icon: 'tabler-circle-check' },
    { label: t('birth_date'), value: formatDate(props.person?.birth_date), icon: 'tabler-calendar' },
    { label: t('gender'), value: genderLabel(props.person?.gender), icon: 'tabler-gender-bigender' },
    { label: t('passport_series'), value: props.person?.passport_series || '-', icon: 'tabler-id' },
    { label: t('passport_issued_by'), value: props.person?.passport_issued_by || '-', icon: 'tabler-building-bank' },
    { label: t('passport_issued_at'), value: formatDate(props.person?.passport_issued_at), icon: 'tabler-calendar' },
    { label: t('address'), value: props.person?.address || '-', icon: 'tabler-map-pin' },
    { label: t('gym'), value: props.person?.gyms?.length ? props.person.gyms.map(gym => gym.name).join(', ') : '-', icon: 'tabler-building' },
])
</script>

<template>
    <Head :title="t('profile')" />

    <Index>
        <template #header>
            <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800 mb-1">
                        {{ t('profile') }}
                    </h2>
                    <div class="text-muted">
                        {{ fullName(person) }}
                    </div>
                </div>
                <Link
                    v-if="page.props.canViewMembers !== false"
                    class="btn btn-secondary"
                    :href="route('person.list', { locale: currentLocale })"
                >
                    {{ t('back') }}
                </Link>
            </div>
        </template>

        <div v-if="profileGyms.length" class="card mb-4 p-3">
            <label class="form-label">{{ t('gym') }}</label>
            <select class="form-select" :value="selectedGymId" @change="selectGym">
                <option v-for="gym in profileGyms" :key="gym.id" :value="gym.id">{{ gym.name }}</option>
            </select>
        </div>
        <div v-if="person.is_blocked && blockInfo.blocked_at" class="alert alert-secondary">
            {{ t('blocked_at') }}: {{ formatDateTimeInYerevan(blockInfo.blocked_at) }}
            <span v-if="blockInfo.blocked_by"> · {{ t('blocked_by') }}: {{ fullName(blockInfo.blocked_by) }}</span>
        </div>
        <div class="card mb-4 overflow-hidden">
            <div class="card-body p-4">
                <div class="d-flex align-items-center gap-4 flex-wrap">
                    <div class="profile-avatar bg-primary text-white">
                        {{ initials }}
                    </div>
                    <div class="flex-grow-1">
                        <div class="d-flex align-items-center gap-2 flex-wrap mb-2">
                            <h3 class="mb-0">{{ fullName(person) }}</h3>
                            <span class="badge bg-label-info">{{ personTypeLabel(person?.type) }}</span>
                            <span class="badge" :class="personStatusClass">{{ personStatusLabel }}</span>
                        </div>
                        <div class="d-flex gap-4 flex-wrap text-muted">
                            <span>
                                <i class="icon-base ti tabler-phone me-1"></i>
                                {{ person?.phone || '-' }}
                            </span>
                            <span>
                                <i class="icon-base ti tabler-mail me-1"></i>
                                {{ person?.email || '-' }}
                            </span>
                            <span>
                                <i class="icon-base ti tabler-key me-1"></i>
                                {{ entryCode?.token || '-' }}
                                <span
                                    v-if="entryCode"
                                    class="badge ms-1"
                                    :class="entryCodeIsActive ? 'bg-label-success' : 'bg-label-danger'"
                                >
                                    {{ entryCodeStatusLabel }}
                                </span>
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4 mb-4">
            <div
                v-for="stat in visitStats"
                :key="stat.label"
                class="col-12 col-sm-6 col-xl-3"
            >
                <component
                    :is="stat.target ? 'a' : 'div'"
                    class="card h-100 stat-card"
                    :class="{ 'stat-card-link': stat.target }"
                    :href="stat.target ? '#memberships-section' : undefined"
                    @click="stat.target && scrollToMemberships($event)"
                >
                    <div class="card-body d-flex align-items-center gap-3">
                        <div
                            class="avatar rounded"
                            :class="stat.className"
                        >
                            <i :class="['icon-base ti', stat.icon]"></i>
                        </div>
                        <div>
                            <div class="text-muted small mb-1">{{ stat.label }}</div>
                            <div class="h4 mb-0">{{ stat.value }}</div>
                        </div>
                    </div>
                </component>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header d-flex align-items-center justify-content-between">
                <div>
                    <h5 class="mb-0">{{ t('personal_information') }}</h5>
                    <small class="text-muted">{{ t('basic_information') }}</small>
                </div>
            </div>
            <div class="card-body">
                <div class="row g-4">
                    <div class="col-lg-6">
                        <div class="profile-info-group h-100">
                            <h6 class="mb-3">{{ t('contact_information') }}</h6>
                            <div
                                v-for="item in primaryInfoItems"
                                :key="item.label"
                                class="profile-info-row"
                            >
                                <div class="profile-info-icon bg-label-primary">
                                    <i :class="['icon-base ti', item.icon]"></i>
                                </div>
                                <div class="flex-grow-1">
                                    <div class="text-muted small">{{ item.label }}</div>
                                    <div class="fw-semibold text-break">{{ item.value }}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="profile-info-group h-100">
                            <h6 class="mb-3">{{ t('additional_information') }}</h6>
                            <div
                                v-for="item in secondaryInfoItems"
                                :key="item.label"
                                class="profile-info-row"
                            >
                                <div class="profile-info-icon bg-label-info">
                                    <i :class="['icon-base ti', item.icon]"></i>
                                </div>
                                <div class="flex-grow-1">
                                    <div class="text-muted small">{{ item.label }}</div>
                                    <div class="fw-semibold text-break">{{ item.value }}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <PersonContactNotes
            :person="person"
            :notes="contactNotes"
            :can-add="canAddContactNote"
            :requires-sales-manager="contactNoteRequiresSalesManager"
            :sales-managers="contactNoteSalesManagers"
        />

        <div id="memberships-section" ref="membershipsSection" class="card memberships-section">
            <div class="card-header pb-0">
                <ul class="nav nav-pills gap-2">
                    <li class="nav-item">
                        <button
                            type="button"
                            class="nav-link"
                            :class="{ active: activeTab === 'memberships' }"
                            @click="activeTab = 'memberships'"
                        >
                            <i class="icon-base ti tabler-id-badge-2 me-1"></i>
                            {{ t('memberships') }}
                        </button>
                    </li>
                    <li class="nav-item">
                        <button
                            type="button"
                            class="nav-link"
                            :class="{ active: activeTab === 'finance' }"
                            @click="activeTab = 'finance'"
                        >
                            <i class="icon-base ti tabler-wallet me-1"></i>
                            {{ t('financial') }}
                        </button>
                    </li>
                    <li v-if="canViewServices" class="nav-item">
                        <button
                            type="button"
                            class="nav-link"
                            :class="{ active: activeTab === 'services' }"
                            @click="activeTab = 'services'"
                        >
                            <i class="icon-base ti tabler-briefcase me-1"></i>
                            {{ serviceT('sales') }}
                        </button>
                    </li>
                </ul>
            </div>

            <div class="card-body pt-4">
                <div v-if="activeTab === 'memberships'">
                    <div
                        v-if="visibleMemberships.length"
                        class="d-flex flex-column gap-4"
                    >
                        <div
                            v-for="membership in visibleMemberships"
                            :key="membership.id"
                            class="membership-card"
                        >
                            <div class="membership-header mb-4">
                                <div class="membership-header-section">
                                    <h5 class="mb-2">{{ membershipPlanName(membership) }}</h5>
                                    <span
                                        class="badge"
                                        :class="membershipStatusClass(membership.status)"
                                    >
                                        {{ membershipStatusLabel(membership.status) }}
                                    </span>
                                </div>
                                <div class="membership-header-section membership-period">
                                    <div>
                                        <div class="text-muted small">{{ t('start') }}</div>
                                        <div class="fw-semibold">{{ formatDate(membership.start_date) }}</div>
                                    </div>
                                    <div>
                                        <div class="text-muted small">{{ t('end') }}</div>
                                        <div class="fw-semibold">{{ formatDate(membership.valid_at || membership.end_date) }}</div>
                                    </div>
                                </div>
                                <div class="membership-header-section payment-box">
                                    <div class="d-flex align-items-center justify-content-end gap-2 flex-wrap mb-2">
                                        <span
                                            class="badge"
                                            :class="membershipPaymentStatusClass(membership)"
                                        >
                                            {{ membershipPaymentStatusLabel(membership) }}
                                        </span>
                                        <Link
                                            v-if="membershipSaleId(membership) && membershipCan('profile', !isFounder)"
                                            class="btn btn-sm btn-outline-primary"
                                            :href="route('membership_sale.payments', {
                                                locale: currentLocale,
                                                id: membershipSaleId(membership),
                                            })"
                                        >
                                            <i class="icon-base ti tabler-cash me-1"></i>
                                            {{ t('payments') }}
                                        </Link>
                                        <button
                                            v-if="membershipPaymentStatus(membership) === 'partial' && !isFounder"
                                            type="button"
                                            class="btn btn-sm btn-outline-warning"
                                            @click="openPaymentReminder(membership)"
                                        >
                                            <i class="icon-base ti tabler-calendar-plus me-1"></i>
                                            {{ t('add_reminder') }}
                                        </button>
                                    </div>
                                    <div
                                        v-if="membershipHasDebt(membership)"
                                        class="text-danger fw-semibold"
                                    >
                                        {{ t('debt_amount', { amount: formatAmount(saleDebtAmount(saleForMembership(membership))) }) }}
                                    </div>
                                    <div
                                        v-else
                                        class="text-success fw-semibold"
                                    >
                                        {{ t('debt_none') }}
                                    </div>
                                </div>
                            </div>

                            <div
                                v-if="membership.trainer"
                                class="trainer-section mb-4"
                            >
                                <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
                                    <div class="d-flex align-items-start gap-3">
                                        <div class="trainer-avatar bg-label-primary">
                                            <i class="icon-base ti tabler-user-star"></i>
                                        </div>
                                        <div>
                                            <div class="text-muted small mb-1">{{ t('trainer') }}</div>
                                            <h6 class="mb-2">{{ trainerName(membership.trainer) }}</h6>
                                            <div
                                                v-if="membership.trainer"
                                                class="trainer-details"
                                            >
                                                <span>
                                                    <i class="icon-base ti tabler-phone me-1"></i>
                                                    {{ membership.trainer.phone || '-' }}
                                                </span>
                                                <span>
                                                    <i class="icon-base ti tabler-mail me-1"></i>
                                                    {{ membership.trainer.email || '-' }}
                                                </span>
                                                <span>
                                                    <i class="icon-base ti tabler-shield-check me-1"></i>
                                                    {{ trainerRoleNames(membership.trainer) }}
                                                </span>
                                                <span>
                                                    <i class="icon-base ti tabler-circle-check me-1"></i>
                                                    {{ trainerStatusLabel(membership.trainer) }}
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="d-flex gap-2 flex-wrap">
                                        <button
                                            type="button"
                                            class="btn btn-sm btn-outline-primary"
                                            disabled
                                        >
                                            <i class="icon-base ti tabler-eye me-1"></i>
                                            {{ t('view_trainer_profile') }}
                                        </button>
                                        <button
                                            type="button"
                                            class="btn btn-sm btn-outline-secondary"
                                            disabled
                                        >
                                            <i class="icon-base ti tabler-chart-bar me-1"></i>
                                            {{ t('trainer_statistics') }}
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <div class="row g-3 mb-4">
                                <div class="col-md-4">
                                    <div class="metric-box">
                                        <div class="text-muted small">{{ t('visit_count') }}</div>
                                        <div class="fw-semibold">
                                            {{ membershipVisitsUsageLabel(membership) }}
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="metric-box">
                                        <div class="text-muted small">{{ t('guests') }}</div>
                                        <div class="fw-semibold">
                                            {{ t('visits_left_used', { left: membership.guest_left ?? 0, used: membership.guest_used ?? 0 }) }}
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="metric-box">
                                        <div class="text-muted small">{{ t('freezes') }}</div>
                                        <div class="fw-semibold">
                                            {{ t('items_left_records', { left: membership.freeze_left ?? 0, count: membership.freezes?.length ?? 0 }) }}
                                        </div>
                                        <div v-if="membership.freeze_days_left != null" class="text-muted small">
                                            {{ t('sales.remaining_freeze_days') }}: {{ membership.freeze_days_left }}
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="row g-4">
                                <div class="col-lg-6">
                                    <div class="subsection">
                                        <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
                                            <h6 class="mb-0">{{ t('freezes') }}</h6>
                                            <Link
                                                v-if="canFreezeMembership(membership)"
                                                class="btn btn-sm btn-outline-primary"
                                                :href="route('membership_sale.freezes', {
                                                    locale: currentLocale,
                                                    id: membershipSaleId(membership),
                                                })"
                                            >
                                                <i class="icon-base ti tabler-snowflake me-1"></i>
                                                {{ t('freeze_membership') }}
                                            </Link>
                                        </div>
                                        <TableScroll
                                            v-if="membership.freezes?.length"
                                        >
                                            <table class="table table-sm table-bordered mb-0">
                                                <thead>
                                                    <tr>
                                                        <th>{{ t('start') }}</th>
                                                        <th>{{ t('end') }}</th>
                                                        <th>{{ t('notes') }}</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <tr
                                                        v-for="freeze in membership.freezes"
                                                        :key="freeze.id"
                                                    >
                                                        <td>{{ formatDate(freeze.start_date) }}</td>
                                                        <td>{{ formatDate(freeze.end_date) }}</td>
                                                        <td>{{ freeze.notes || '-' }}</td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </TableScroll>
                                        <div
                                            v-else
                                            class="empty-state"
                                        >
                                            {{ t('no_freezes') }}
                                        </div>
                                    </div>
                                </div>

                                <div class="col-lg-6">
                                    <div class="subsection">
                                        <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
                                            <h6 class="mb-0">{{ t('guests') }}</h6>
                                            <Link
                                                v-if="canAddGuest(membership)"
                                                class="btn btn-sm btn-outline-secondary"
                                                :href="route('membership_sale.guests', {
                                                    locale: currentLocale,
                                                    id: membershipSaleId(membership),
                                                })"
                                            >
                                                <i class="icon-base ti tabler-user-plus me-1"></i>
                                                {{ t('add_guest') }}
                                            </Link>
                                        </div>
                                        <TableScroll
                                            v-if="membership.guests?.length"
                                        >
                                            <table class="table table-sm table-bordered mb-0">
                                                <thead>
                                                    <tr>
                                                        <th>{{ t('full_name') }}</th>
                                                        <th>{{ t('phone_number') }}</th>
                                                        <th>{{ t('added_at') }}</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <tr
                                                        v-for="guest in membership.guests"
                                                        :key="guest.id"
                                                    >
                                                        <td>{{ guestName(guest) }}</td>
                                                        <td>{{ guest.guest?.phone || '-' }}</td>
                                                        <td>{{ formatDate(guest.created_at) }}</td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </TableScroll>
                                        <div
                                            v-else
                                            class="empty-state"
                                        >
                                            {{ t('no_guests') }}
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div
                        v-else
                        class="empty-state py-5"
                    >
                        {{ t('no_memberships') }}
                    </div>
                    <Pagination :paginator="membershipHistory" list="membershipHistory" />
                </div>

                <div v-else-if="activeTab === 'finance'">
                    <div class="row g-4 mb-4">
                        <div class="col-md-6 col-xl">
                            <div class="finance-card border-danger">
                                <div class="text-muted small">{{ t('total_debt') }}</div>
                                <div class="h4 mb-0 text-danger">{{ formatAmount(totalDebt) }}</div>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl">
                            <div class="finance-card">
                                <div class="text-muted small">{{ t('amount_due') }}</div>
                                <div class="h4 mb-0">{{ formatAmount(finalPriceTotal) }}</div>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl">
                            <div class="finance-card border-success">
                                <div class="text-muted small">{{ t('amount_paid') }}</div>
                                <div class="h4 mb-0 text-success">{{ formatAmount(netPaidAmount) }}</div>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl">
                            <div class="finance-card border-warning">
                                <div class="text-muted small">{{ t('refunded_amount') }}</div>
                                <div class="h4 mb-0 text-warning">{{ formatAmount(refundedAmount) }}</div>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl">
                            <div class="finance-card border-info">
                                <div class="text-muted small">{{ t('refund_due') }}</div>
                                <div class="h4 mb-0 text-info">{{ formatAmount(refundDueAmount) }}</div>
                            </div>
                        </div>
                    </div>

                    <TableScroll>
                        <table class="table table-bordered align-middle">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>{{ t('type') }}</th>
                                    <th>{{ t('membership') }}</th>
                                    <th>{{ t('amount') }}</th>
                                    <th>{{ t('state') }}</th>
                                    <th>{{ t('payment_method') }}</th>
                                    <th>{{ t('date') }}</th>
                                    <th>{{ t('notes') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="payment in visibleTransactions"
                                    :key="payment.id"
                                    :class="{ 'table-danger': payment.type === 'refund' }"
                                >
                                    <td>{{ payment.id }}</td>
                                    <td>{{ transactionTypeLabel(payment.type) }}</td>
                                    <td>{{ salePlanName(payment.membership_sale) }}</td>
                                    <td>{{ formatAmount(payment.amount) }}</td>
                                    <td>{{ paymentStatusLabel(payment.status) }}</td>
                                    <td>{{ translatedName(payment.payment_method) }}</td>
                                    <td>{{ formatDate(payment.created_at) }}</td>
                                    <td>{{ payment.notes || '-' }}</td>
                                </tr>
                                <tr v-if="!visibleTransactions.length">
                                    <td
                                        colspan="8"
                                        class="text-center text-muted"
                                    >
                                        {{ t('no_transactions') }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </TableScroll>
                    <Pagination :paginator="paymentHistory" list="paymentHistory" />
                </div>

                <div v-else-if="canViewServices && activeTab === 'services'">
                    <TableScroll v-if="serviceHistory.data.length">
                        <table class="table table-bordered align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>{{ serviceT('name') }}</th>
                                    <th>{{ serviceT('price') }}</th>
                                    <th>{{ serviceT('starts_on') }}</th>
                                    <th>{{ serviceT('ends_on') }}</th>
                                    <th>{{ serviceT('used') }}</th>
                                    <th>{{ serviceT('status') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="sale in serviceHistory.data" :key="sale.id">
                                    <td>{{ sale.name }}</td>
                                    <td>{{ formatAmount(sale.price) }}</td>
                                    <td>{{ formatDate(sale.starts_on) }}</td>
                                    <td>{{ formatDate(sale.ends_on) }}</td>
                                    <td>{{ serviceUsageLabel(sale) }}</td>
                                    <td>
                                        <span class="badge" :class="sale.status === 'active' ? 'bg-label-success' : 'bg-label-danger'">
                                            {{ serviceT(sale.status) }}
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </TableScroll>
                    <div v-else class="empty-state py-5">{{ serviceT('no_sales') }}</div>
                    <Pagination :paginator="serviceHistory" list="serviceHistory" />
                </div>
            </div>
        </div>

        <PaymentReminderModal
            v-model:scheduled-at="reminderForm.reminder_scheduled_at"
            v-model:recipient-ids="reminderForm.reminder_recipient_ids"
            v-model:title="reminderForm.reminder_title"
            v-model:description="reminderForm.reminder_description"
            :show="reminderModalOpen"
            :person-name="fullName(person)"
            :debt-amount="selectedReminderDebt"
            :users="reminderUsers"
            :errors="reminderForm.errors"
            :processing="reminderForm.processing"
            :confirm-text="t('schedule_reminder')"
            @close="closePaymentReminder"
            @confirm="submitPaymentReminder"
        />
    </Index>
</template>

<style scoped>
.profile-avatar {
    align-items: center;
    border-radius: 8px;
    display: flex;
    font-size: 1.75rem;
    font-weight: 700;
    height: 72px;
    justify-content: center;
    width: 72px;
}

.stat-card {
    border-left: 4px solid var(--bs-primary);
}

.stat-card-link {
    color: inherit;
    cursor: pointer;
    text-decoration: none;
    text-align: left;
    width: 100%;
}

.stat-card-link:hover,
.stat-card-link:focus-visible {
    border-color: var(--bs-primary);
}

.memberships-section {
    scroll-margin-top: 6rem;
}

.avatar {
    align-items: center;
    display: flex;
    font-size: 1.4rem;
    height: 46px;
    justify-content: center;
    width: 46px;
}

.metric-box,
.finance-card,
.subsection {
    background: var(--bs-body-bg);
    border: 1px solid var(--bs-border-color);
    border-radius: 8px;
    padding: 1rem;
}

.profile-info-group {
    background: var(--bs-body-bg);
    border: 1px solid var(--bs-border-color);
    border-radius: 8px;
    padding: 1rem 1.25rem;
}

.profile-info-row {
    align-items: center;
    border-bottom: 1px solid var(--bs-border-color);
    display: flex;
    gap: .875rem;
    padding: .75rem 0;
}

.profile-info-row:last-child {
    border-bottom: 0;
    padding-bottom: 0;
}

.profile-info-row:first-of-type {
    padding-top: 0;
}

.profile-info-icon {
    align-items: center;
    border-radius: 8px;
    display: flex;
    flex: 0 0 38px;
    height: 38px;
    justify-content: center;
    width: 38px;
}

.membership-card {
    border: 1px solid var(--bs-border-color);
    border-radius: 8px;
    padding: 1.25rem;
}

.membership-header {
    align-items: stretch;
    display: grid;
    gap: 1rem;
    grid-template-columns: minmax(0, 1.2fr) minmax(220px, .9fr) minmax(260px, 1fr);
}

.membership-header-section {
    min-width: 0;
}

.membership-period {
    background: var(--bs-body-bg);
    border-radius: 8px;
    display: flex;
    gap: 1.25rem;
    padding: .75rem 1rem;
}

.trainer-section {
    background: var(--bs-body-bg);
    border: 1px solid var(--bs-border-color);
    border-radius: 8px;
    padding: 1rem;
}

.trainer-avatar {
    align-items: center;
    border-radius: 8px;
    display: flex;
    font-size: 1.4rem;
    height: 48px;
    justify-content: center;
    width: 48px;
}

.trainer-details {
    color: var(--bs-secondary-color);
    display: flex;
    flex-wrap: wrap;
    gap: .5rem 1.25rem;
    font-size: .875rem;
}

.payment-box {
    background: var(--bs-body-bg);
    border-radius: 8px;
    padding: .75rem 1rem;
    text-align: right;
}

.finance-card {
    height: 100%;
    border-left-width: 4px;
}

.empty-state {
    align-items: center;
    background: var(--bs-body-bg);
    border: 1px dashed var(--bs-border-color);
    border-radius: 8px;
    color: var(--bs-secondary-color);
    display: flex;
    justify-content: center;
    min-height: 72px;
    text-align: center;
}

@media (max-width: 991.98px) {
    .membership-header {
        grid-template-columns: 1fr;
    }

    .payment-box {
        text-align: left;
    }

    .payment-box .justify-content-end {
        justify-content: flex-start !important;
    }
}
</style>
