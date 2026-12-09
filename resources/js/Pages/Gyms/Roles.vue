<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import Index from '@/Layouts/Index.vue';
import { changedRolePermissions, copyRolePermissions } from '@/utils/gymRoles';

const props = defineProps({
    gym: Object, gyms: Array, isOwner: Boolean, storageReady: Boolean, configured: Boolean,
    canInitialize: Boolean, draft: Object, roles: Array, permissions: Array, readProblem: String,
    deliveryMode: String, restrictionsActive: Boolean, text: Object,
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
const modules = computed(() => [...new Map(editor.value.permissions.map(permission =>
    [permission.module, { key: permission.module, label: permission.moduleLabel }])).values()]);

const accept = data => {
    editor.value = { ...data };
    original.value = copyRolePermissions(data.roles);
    form.roles = copyRolePermissions(data.roles);
    errors.value = {};
    stale.value = false;
};
watch(() => [props.gym, props.draft, props.roles, props.storageReady, props.readProblem, props.text], () => {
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
                                <div v-for="module in modules" :key="module.key" class="mb-4">
                                    <h5>{{ module.label }}</h5>
                                    <div class="table-responsive">
                                        <table class="table table-bordered align-middle role-permissions">
                                            <caption class="visually-hidden">{{ module.label }} — {{ editor.text.title }}</caption>
                                            <thead><tr>
                                                <th scope="col">{{ editor.text.permission }}</th>
                                                <th v-for="role in editor.roles" :key="role.key" scope="col" class="text-center">{{ role.label }}</th>
                                            </tr></thead>
                                            <tbody><tr v-for="permission in editor.permissions.filter(item => item.module === module.key)" :key="permission.key">
                                                <th scope="row">{{ permission.label }}</th>
                                                <td v-for="role in editor.roles" :key="role.key" class="text-center">
                                                    <input v-model="form.roles[role.key]" :value="permission.key" type="checkbox" class="form-check-input"
                                                        :aria-label="`${role.label}: ${permission.label}`" />
                                                </td>
                                            </tr></tbody>
                                        </table>
                                    </div>
                                </div>
                                <div v-for="(messages, field) in errors" :key="field" class="text-danger mb-2" role="alert">{{ messages.join(' ') }}</div>
                                <p v-if="dirty" class="text-muted" role="status">{{ editor.text.changes }}</p>
                                <button v-if="editable" type="submit" class="btn btn-primary" :disabled="busy || !dirty || stale">
                                    {{ busy ? editor.text.saving : editor.text.save }}
                                </button>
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
</style>
