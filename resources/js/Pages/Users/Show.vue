<script setup>
import { translate } from '/resources/js/trans'
import { usePage as useTranslationPage } from '@inertiajs/vue3'
import Index from '@/Layouts/Index.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputLabel from '@/Components/InputLabel.vue';

const translationPage = useTranslationPage()
const t = (key, replacements = {}) => translate(translationPage.props.translations, `app.${key}`, replacements)

const page = usePage();
const currentLocale = page.props.locale ?? "hy";
const isFounder = computed(() =>
    page.props.auth?.user?.roles?.some((role) => role.name === 'founder' || role.name === 'sales_manager'),
);

const props = defineProps({
    user: Object,
    roles: Array,
    selectedEntryCodeId: Number,
    lastAttendance: Object,
    canViewStaffList: Boolean,
    canRecordStaffAttendance: { type: Boolean, default: null },
});

const canRecordAttendance = computed(() => props.canRecordStaffAttendance ?? !isFounder.value);

const localDateTime = () => {
    const date = new Date();
    date.setMinutes(date.getMinutes() - date.getTimezoneOffset());

    return date.toISOString().slice(0, 16);
};

const staffAttendanceForm = useForm({
    action: 'entry',
    manual_datetime: localDateTime(),
});

const staffInside = () => props.lastAttendance?.direction === 'entry';

const recordAttendance = (action) => {
    if (!canRecordAttendance.value) {
        return;
    }

    staffAttendanceForm.action = action;
    staffAttendanceForm.post(route('user.attendance.store', {
        locale: currentLocale,
        id: props.user.id,
    }), { preserveScroll: true });
};
</script>

<template>
    <Head :title="t('staff_reports.user_data')" />
    <Index>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                {{ t('staff_reports.user_details') }}
            </h2>
        </template>

        <div class="card">
            <h5 class="card-header">{{ t('staff_reports.user_details_2') }}</h5>
            <div class="card-body">
                <div class="row mb-3">
                    <div class="col-md-3 fw-bold">{{ t('auth.name') }}</div>
                    <div class="col-md-9">{{ user.name }}</div>
                </div>
                <div class="row mb-3">
                    <div class="col-md-3 fw-bold">{{ t('filter.surname') }}</div>
                    <div class="col-md-9">{{ user.surname }}</div>
                </div>
                <div class="row mb-3">
                    <div class="col-md-3 fw-bold">{{ t('auth.email') }}</div>
                    <div class="col-md-9">{{ user.email }}</div>
                </div>
                <div class="row mb-3">
                    <div class="col-md-3 fw-bold">{{ t('filter.phone') }}</div>
                    <div class="col-md-9">{{ user.phone }}</div>
                </div>
                <div class="row mb-3">
                    <div class="col-md-3 fw-bold">{{ t('staff_reports.roles') }}</div>
                    <div class="col-md-9">
                        <span v-for="role in roles" :key="role" class="badge bg-primary me-1">
                            {{ role }}
                        </span>
                    </div>
                </div>
                <div class="row mb-3">
                    <div class="col-md-3 fw-bold">{{ t('status.status') }}</div>
                    <div class="col-md-9">
                        <span :class="user.active ? 'text-success' : 'text-danger'">
                            {{ user.active ? t('status.active') : t('status.inactive') }}
                        </span>
                    </div>
                </div>
                <div class="row mb-3" v-if="selectedEntryCodeId">
                    <div class="col-md-3 fw-bold">{{ t('staff_reports.entry_code') }}</div>
                    <div class="col-md-9">{{ selectedEntryCodeId }}</div>
                </div>
            </div>
            <div class="card-footer">
                <div v-if="canRecordStaffAttendance !== false" class="border rounded p-3 mb-3">
                    <div class="fw-semibold mb-2">{{ t('operations.staff_entry_exit') }}</div>
                    <input
                        v-model="staffAttendanceForm.manual_datetime"
                        type="datetime-local"
                        class="form-control mb-2"
                    >
                    <div v-if="staffAttendanceForm.errors.action" class="text-danger small mb-2">
                        {{ staffAttendanceForm.errors.action }}
                    </div>
                    <div class="d-flex gap-2">
                        <button
                            type="button"
                            class="btn btn-success"
                            :disabled="!canRecordAttendance || staffAttendanceForm.processing || staffInside()"
                            @click="recordAttendance('entry')"
                        >
                            {{ t('operations.record_entry') }}
                        </button>
                        <button
                            type="button"
                            class="btn btn-outline-secondary"
                            :disabled="!canRecordAttendance || staffAttendanceForm.processing || !staffInside()"
                            @click="recordAttendance('exit')"
                        >
                            {{ t('operations.record_exit') }}
                        </button>
                    </div>
                </div>

                <Link v-if="canViewStaffList" :href="route('user.list', { locale: currentLocale })" class="btn btn-secondary">
                    {{ t('staff_reports.return_to_list') }}
                </Link>
            </div>
        </div>
    </Index>
</template>
