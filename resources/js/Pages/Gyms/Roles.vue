<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import Index from '@/Layouts/Index.vue';
import { changedRolePermissions, copyRolePermissions, displayGymRoles, permissionSelection, withPermissionSelection } from '@/utils/gymRoles';

const props = defineProps({
    gym: Object, gyms: Array, isOwner: Boolean, storageReady: Boolean, configured: Boolean,
    canInitialize: Boolean, draft: Object, roles: Array, permissions: Array, readProblem: String,
    deliveryMode: String, restrictionsActive: Boolean, text: Object, moduleAvailability: Object,
});
const page = usePage();
const locale = computed(() => page.props.locale ?? 'en');
const editor = ref({ ...props });
const form = reactive({ roles: {} });
const original = ref({});
const busy = ref(false);
const message = ref('');
const failure = ref('');
const errors = ref({});
const stale = ref(false);
const patch = computed(() => changedRolePermissions(form.roles, original.value));
const dirty = computed(() => Object.keys(patch.value).length > 0);
const editable = computed(() => editor.value.configured && editor.value.storageReady && !editor.value.readProblem);
const visibleRoles = computed(() => displayGymRoles(editor.value.roles));
const modules = computed(() => {
    const grouped = new Map();
    for (const permission of editor.value.permissions) {
        if (!grouped.has(permission.module)) {
            const availability = editor.value.moduleAvailability?.[permission.module];
            grouped.set(permission.module, {
                key: permission.module, label: permission.moduleLabel, permissions: [],
                enabled: !editor.value.restrictionsActive || availability?.enabled === true,
                unavailableMessage: availability?.message,
            });
        }
        grouped.get(permission.module).permissions.push(permission);
    }
    return [...grouped.values()];
});
const moduleKeys = module => module.permissions.map(permission => permission.key);
const moduleSelection = (role, module) => permissionSelection(form.roles[role] ?? [], moduleKeys(module));
const selectModule = (role, module, checked) => {
    if (!module.enabled) return;
    form.roles[role] = withPermissionSelection(form.roles[role] ?? [], moduleKeys(module), checked);
};

const moduleDirty = key => editor.value.permissions
    .filter(permission => permission.module === key)
    .some(permission => editor.value.roles.some(role =>
        (form.roles[role.key] ?? []).includes(permission.key)
            !== (original.value[role.key] ?? []).includes(permission.key)));

const accept = data => {
    editor.value = { ...data };
    original.value = copyRolePermissions(data.roles);
    form.roles = copyRolePermissions(data.roles);
    errors.value = {};
    stale.value = false;
};
watch(() => [props.gym, props.draft, props.roles, props.storageReady, props.readProblem, props.text, props.moduleAvailability], () => {
    accept({ ...props });
    failure.value = '';
    message.value = '';
}, { immediate: true });

const save = async initialize => {
    if (busy.value || (initialize ? !editor.value.canInitialize : !editable.value || !dirty.value || stale.value)) return;
    busy.value = true;
    failure.value = '';
    message.value = '';
    errors.value = {};
    try {
        const params = { locale: locale.value, gym: editor.value.gym.id };
        const response = initialize
            ? await axios.post(route('gym.roles.initialize', params), {}, { headers: { Accept: 'application/json' } })
            : await axios.patch(route('gym.roles.update', params), {
                draft_uuid: editor.value.draft.uuid, version: editor.value.draft.version, roles: patch.value,
            }, { headers: { Accept: 'application/json' } });
        accept(response.data.editor);
        message.value = response.data.message;
    } catch (error) {
        const status = error.response?.status;
        stale.value = status === 409;
        errors.value = error.response?.data?.errors ?? {};
        failure.value = status === 409 ? editor.value.text.stale
            : status === 422 ? editor.value.text.validation_failed
                : status === 503 ? editor.value.text.storage_missing : editor.value.text.failed;
    } finally {
        busy.value = false;
    }
};

const selectGym = event => {
    const id = event.target.value;
    event.target.value = String(editor.value.gym?.id ?? '');
    if (id && String(editor.value.gym?.id) !== id) {
        router.get(route('gym.roles.edit', { locale: locale.value, gym: id }));
    }
};
const reload = () => router.reload({ preserveState: false, preserveScroll: true });
const beforeUnload = event => {
    if (dirty.value) { event.preventDefault(); event.returnValue = ''; }
};
let removeNavigationGuard;
onMounted(() => {
    removeNavigationGuard = router.on('before', event => {
        if (busy.value || (dirty.value && !window.confirm(editor.value.text.unsaved_confirm))) event.preventDefault();
    });
    window.addEventListener('beforeunload', beforeUnload);
});
onBeforeUnmount(() => {
    removeNavigationGuard?.();
    window.removeEventListener('beforeunload', beforeUnload);
});
</script>

<template>
    <Head :title="editor.text.title" />
    <Index>
        <template #header><h2>{{ editor.text.title }}<span v-if="editor.gym"> — {{ editor.gym.name }}</span></h2></template>
        <div v-if="!editor.restrictionsActive" class="alert alert-info" role="status">{{ editor.text.draft_notice }}</div>
        <div v-else class="alert alert-info" role="status">{{ editor.text.live_notice }}</div>
        <div v-if="message" class="alert alert-success" role="status">{{ message }}</div>
        <div v-if="failure" class="alert alert-danger" role="alert">
            <p class="mb-2">{{ failure }}</p>
            <button type="button" class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="reload">{{ editor.text.reload }}</button>
        </div>
        <div class="card">
            <div class="card-body">
                <div v-if="editor.isOwner" class="mb-3">
                    <label class="form-label" for="roles-gym">{{ editor.text.choose_gym }}</label>
                    <select id="roles-gym" class="form-select" :value="editor.gym?.id ?? ''" :disabled="busy" @change="selectGym">
                        <option value="" disabled>{{ editor.text.choose_gym }}</option>
                        <option v-for="gym in editor.gyms" :key="gym.id" :value="gym.id">{{ gym.name }}</option>
                    </select>
                </div>
                <p class="text-muted">{{ editor.text.scope_notice }}</p>
                <p class="small text-muted">{{ editor.text.bulk_permissions_notice }}</p>
                <p class="text-muted">{{ editor.text.owner_notice }}</p>
                <template v-if="editor.gym">
                    <div v-if="!editor.storageReady" class="alert alert-warning" role="status">{{ editor.text.storage_missing }}</div>
                    <div v-else-if="editor.readProblem" class="alert alert-warning" role="alert">{{ editor.readProblem }}</div>
                    <template v-else>
                        <div v-if="!editor.configured" class="alert alert-warning" role="status">
                            <p class="mb-2">{{ editor.canInitialize ? editor.text.not_configured : editor.text.initialize_in_sev }}</p>
                            <button v-if="editor.canInitialize" type="button" class="btn btn-primary" :disabled="busy" @click="save(true)">
                                {{ busy ? editor.text.initializing : editor.text.initialize }}
                            </button>
                        </div>
                        <p class="small text-muted">{{ editor.text.delivery[editor.deliveryMode] }}</p>
                        <form @submit.prevent="save(false)">
                            <fieldset :disabled="busy || !editable || stale">
                                <legend class="visually-hidden">{{ editor.text.title }}</legend>
                                <details v-for="(module, index) in modules" :key="module.key" name="gym-role-modules"
                                    :open="index === 0" class="role-module mb-3">
                                    <summary class="role-module-summary">
                                        <span class="fw-semibold">{{ module.label }}</span>
                                        <span v-if="!module.enabled" class="badge bg-label-secondary ms-2">{{ editor.text.module_unavailable }}</span>
                                        <span v-if="moduleDirty(module.key)" class="badge bg-label-warning ms-2">{{ editor.text.changes }}</span>
                                    </summary>
                                    <p v-if="module.key === 'entry_control'" class="small text-muted m-3">{{ editor.text.entry_control_notice }}</p>
                                    <p v-if="module.key === 'finance'" class="small text-muted m-3">{{ editor.text.finance_notice }}</p>
                                    <p v-if="module.key === 'salaries'" class="small text-muted m-3">{{ editor.text.salary_notice }}</p>
                                    <p v-if="!module.enabled" class="alert alert-secondary m-3" role="status">{{ module.unavailableMessage }}</p>
                                    <fieldset :disabled="!module.enabled" class="m-0">
                                        <legend class="visually-hidden">{{ module.label }}</legend>
                                    <div class="table-responsive">
                                        <table class="table table-bordered align-middle role-permissions">
                                            <caption class="visually-hidden">{{ module.label }} — {{ editor.text.title }}</caption>
                                            <thead><tr>
                                                <th scope="col">{{ editor.text.permission }}</th>
                                                <th v-for="role in visibleRoles" :key="role.key" scope="col" class="text-center">{{ role.label }}</th>
                                            </tr></thead>
                                            <tbody>
                                            <tr v-if="module.permissions.length > 1" class="role-module-selection">
                                                <th scope="row">{{ editor.text.all_section_permissions }}</th>
                                                <td v-for="role in visibleRoles" :key="role.key" class="text-center">
                                                    <input type="checkbox" class="form-check-input"
                                                        :checked="moduleSelection(role.key, module).all"
                                                        :indeterminate="moduleSelection(role.key, module).partial"
                                                        :aria-label="`${role.label}: ${module.label} — ${editor.text.all_section_permissions}`"
                                                        @change="selectModule(role.key, module, $event.target.checked)" />
                                                </td>
                                            </tr>
                                            <tr v-for="permission in module.permissions" :key="permission.key">
                                                <th scope="row">{{ permission.label }}</th>
                                                <td v-for="role in visibleRoles" :key="role.key" class="text-center">
                                                    <input v-model="form.roles[role.key]" :value="permission.key" type="checkbox" class="form-check-input"
                                                        :aria-label="`${role.label}: ${permission.label}`" />
                                                </td>
                                            </tr></tbody>
                                        </table>
                                    </div>
                                    </fieldset>
                                </details>
                                <div v-for="(messages, field) in errors" :key="field" class="text-danger mb-2" role="alert">{{ messages.join(' ') }}</div>
                                <div v-if="editable" class="role-save-bar">
                                    <div class="small text-muted" role="status">
                                        <div>{{ editor.text.save_all_notice }}</div>
                                        <div v-if="dirty">{{ editor.text.changes }}</div>
                                    </div>
                                    <button type="submit" class="btn btn-primary" :disabled="busy || !dirty || stale">
                                        {{ busy ? editor.text.saving : editor.text.save }}
                                    </button>
                                </div>
                            </fieldset>
                        </form>
                    </template>
                </template>
            </div>
        </div>
    </Index>
</template>

<style scoped>
.role-permissions { min-width: 1050px; }
.role-permissions th:first-child { min-width: 230px; }
.role-permissions input { min-width: 1.1rem; min-height: 1.1rem; }
.role-module-selection > * { background: var(--bs-tertiary-bg, #f8f9fa); }
.role-module { border: 1px solid var(--bs-border-color, #ddd); border-radius: .5rem; overflow: hidden; }
.role-module-summary { padding: .85rem 1rem; cursor: pointer; background: var(--bs-tertiary-bg, #f8f9fa); }
.role-module-summary:focus-visible { outline: 2px solid var(--bs-primary, #7367f0); outline-offset: -2px; }
.role-module .table-responsive { margin: 0; }
.role-module table { margin-bottom: 0; }
.role-save-bar { position: sticky; bottom: 0; z-index: 2; display: flex; align-items: center;
    justify-content: space-between; flex-wrap: wrap; gap: .75rem; padding: 1rem 0;
    background: var(--bs-body-bg, #fff); border-top: 1px solid var(--bs-border-color, #ddd); }
</style>
