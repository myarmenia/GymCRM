<script setup>
import { translate } from '/resources/js/trans'
import { usePage as useTranslationPage } from '@inertiajs/vue3'
import { computed, ref, watch, onMounted } from 'vue';
import Index from '@/Layouts/Index.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { useTrans } from '/resources/js/trans';
import axios from 'axios';
import MultiSelect from '@/Components/MultiSelect.vue';
import { useStaffRoleSelection } from '@/composables/useStaffRoleSelection.js';

const translationPage = useTranslationPage()
const t = (key, replacements = {}) => translate(translationPage.props.translations, `app.${key}`, replacements)


const page = usePage();
const currentLocale = page.props.locale ?? "en";

const props = defineProps({
  roles: Array,
  scopedRoleSelection: Boolean,
  rolePublication: String,
  staffGymId: Number,
  staffGymName: String,
  selectedRoleNames: Array,
  roleSelectionLabels: Object,
  gyms: Array,
  canSelectGym: Boolean,
  entryCodes: Array,
});


// const selectedGymId = ref(null);
const entryCodes = ref([]);
const imagePreview = ref(null);


const form = useForm({
    name: '',
    surname: '',
    phone: '',
    email: '',
    password: '',
    password_confirmation: '',
    passport_number: '',
    passport_expire_at: '',
    birth_date: '',
    image: null,
    roles: [],
    active: true,
    gym_id: null,
    entry_code_id: null,
    role_publication: null,
    staff_version: null,
});

// Watch for gym change to load entry codes dynamically
// watch(selectedGymId, async (newGymId) => {
//     if (newGymId) {
//         try {
//             const response = await axios.get(route('entry-code.by-gym', {
//                 locale: currentLocale,
//                 gymId: newGymId
//             }));
//             entryCodes.value = response.data;
//             // Reset entry_code_id when gym changes
//             form.entry_code_id = null;
//         } catch (error) {
//             console.error('Failed to load entry codes', error);
//             entryCodes.value = [];
//         }
//     } else {
//         entryCodes.value = [];
//         form.entry_code_id = null;
//     }
// });

watch(() => form.gym_id, async (newGymId) => {
    if (newGymId) {
        try {
            const response = await axios.get(route('entry-code.by-gym', {
                locale: currentLocale,
                gymId: newGymId
            }));

            entryCodes.value = response.data;
            form.entry_code_id = null;
        } catch (error) {
            console.error('Failed to load entry codes', error);
            entryCodes.value = [];
        }
    } else {
        entryCodes.value = [];
        form.entry_code_id = null;
    }
});

onMounted(async () => {
    // If user can select gym and there's an initial gym, load entry codes for that gym
    console.log(props.entryCodes, 'initial entry codes');
    if (props.entryCodes.length) {
        entryCodes.value = props.entryCodes;
    } else {
        entryCodes.value = [];
    }
})

// Handle gym selection change
// const onGymChange = (event) => {
//     const gymId = event.target.value;
//     selectedGymId.value = gymId;
//     form.gym_id = gymId;
// };

const onGymChange = (event) => {
    const gymId = Number(event.target.value) || null;

    // selectedGymId.value = gymId;
    form.gym_id = gymId;
};

// Handle entry code selection change
const onEntryCodeChange = (event) => {
    form.entry_code_id = event.target.value;
};

const onImageChange = (event) => {
    const file = event.target.files?.[0] ?? null;
    form.image = file;
    imagePreview.value = file ? URL.createObjectURL(file) : null;
};


// onMounted(async () => {
//     await nextTick();

//     const $roles = window.$('#roles');
//     const $gyms = window.$('#gyms');

//     if ($gyms.length && props.canSelectGym) {
//         $gyms.select2({
//             width: '100%',
//             placeholder: 'Choose gym'
//         });
//         $gyms.on('change', onGymChange);
//     }

//     if ($roles.length) {
//         $roles.select2({
//             width: '100%',
//             placeholder: 'Choose roles'
//         });
//         $roles.on('change', function () {
//             form.roles = window.$(this).val();
//         });
//     }
// });


const { availableRoles, rolesLoading, roleSelectionBlocked, roleSelectionKey, reloadRoles } = useStaffRoleSelection(props, form, currentLocale);

const roleOptions = computed(() => {
    return availableRoles.value.map(role => ({
        label: useTrans(`page.roles.${role.name}`),
        value: role.name,
    }));
});

const gymOptions = computed(() => {
    return props.gyms.map(gym => ({
        label: gym.name,
        value: gym.id,
    }));
});




const submit = () => {
    form.post(route('user.store', { locale: currentLocale }), {
        forceFormData: true,
        onError: (errors) => {
            if (errors.password || errors.password_confirmation) {
                form.reset('password', 'password_confirmation');
            }
        }
    });
};
</script>

<template>
    <Head :title="t('operations.add_new_employee')" />

    <Index>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">{{ t('operations.user_add_new_employee') }}</h2>
        </template>

        <div class="card mb-6">
            <h5 class="card-header">{{ t('operations.add_new_employee') }}</h5>
            <form @submit.prevent="submit" class="card-body">
                <h6>{{ t('operations.1_account_details') }}</h6>
                <div class="row g-6">
                    <!-- Gym selection (only for owner) -->
                    <div v-if="scopedRoleSelection && !canSelectGym" class="col-md-12">
                        <InputLabel class="form-label" :value="t('sidebar.gym')" />
                        <p class="form-control-plaintext">{{ staffGymName }}</p>
                    </div>
                    <div v-if="canSelectGym" class="col-md-12 select2-primary">
                        <InputLabel for="gyms" class="form-label" :value="t('sidebar.gym')" />

                        <select class="form-select" v-model="form.gym_id" @change="onGymChange">
                            <option value="" disabled>{{ t('operations.select_gym') }}</option>


                            <option
                                v-for="gym in gymOptions"
                                :key="gym.value"
                                :value="gym.value"
                            >
                                {{ gym.label }}
                            </option>
                        </select>

                        <!-- <select id="gyms" class="select2 form-select">
                            <option disabled selected>{{ t('ui.choose_gym') }}</option>
                            <option
                                v-for="gym in gymOptions"
                                :key="gym.value"
                                :value="gym.value"
                            >
                                {{ gym.text }}
                            </option>
                        </select> -->
                        <InputError class="mt-2" :message="form.errors.gym_id" />
                    </div>

                    <!-- Entry Code dropdown (appears after gym is selected) -->
                    <div v-if="entryCodes.length" class="col-md-12 select2-primary">
                        <InputLabel for="entry_codes" class="form-label" :value="t('people.entry_code')" />
                        <select id="entry_codes" class="form-select" @change="onEntryCodeChange">
                            <option :value="null">{{ t('people.none') }}</option>
                            <option v-for="code in entryCodes" :key="code.id" :value="code.id">
                                {{ code.token }} ({{ code.gym?.name || t('people.without_gym') }}) {{ code.type }}
                            </option>
                        </select>
                        <InputError class="mt-2" :message="form.errors.entry_code_id" />
                    </div>

                    <!-- Rest of the fields (name, surname, password, etc.) remain unchanged -->
                    <div class="col-md-6">
                        <InputLabel for="name" class="form-label" :value="t('auth.name')" />
                        <TextInput id="name" type="text" class="form-control" v-model="form.name" autofocus tabindex="1" :placeholder="t('people.enter_name')" />
                        <InputError class="mt-2" :message="form.errors.name" />
                    </div>
                    <div class="col-md-6">
                        <InputLabel for="surname" class="form-label" :value="t('filter.surname')" />
                        <TextInput id="surname" type="text" class="form-control" v-model="form.surname" tabindex="2" :placeholder="t('people.enter_surname')" />
                        <InputError class="mt-2" :message="form.errors.surname" />
                    </div>
                    <div class="col-md-6">
                        <div class="form-password-toggle">
                            <label class="form-label">{{ t('auth.password') }}</label>
                            <div class="input-group input-group-merge">
                                <input type="password" v-model="form.password" tabindex="3" class="form-control" placeholder="············">
                                <span class="input-group-text cursor-pointer"><i class="icon-base ti tabler-eye-off"></i></span>
                            </div>
                            <InputError :message="form.errors.password" />
                        </div>
                    </div>
                    <div class="col-md-6">
                        <InputLabel for="email" class="form-label" :value="t('auth.email')" />
                        <TextInput id="email" type="email" class="form-control" v-model="form.email" tabindex="5" :placeholder="t('people.enter_email')" />
                        <InputError :message="form.errors.email" />
                    </div>
                    <div class="col-md-6">
                        <div class="form-password-toggle">
                            <label class="form-label">{{ t('operations.confirm_password') }}</label>
                            <div class="input-group input-group-merge">
                                <input type="password" v-model="form.password_confirmation" tabindex="4" class="form-control" placeholder="············">
                                <span class="input-group-text cursor-pointer"><i class="icon-base ti tabler-eye-off"></i></span>
                            </div>
                            <InputError :message="form.errors.password_confirmation" />
                        </div>
                    </div>
                    <div class="col-md-6">
                        <InputLabel for="phone" class="form-label" :value="t('people.phone_number')" />
                        <TextInput id="phone" type="text" class="form-control" v-model="form.phone" tabindex="6" placeholder="+374 58 79 98 94" />
                        <InputError :message="form.errors.phone" />
                    </div>
                    <div class="col-md-6 select2-primary">
                        <InputLabel for="roles" class="form-label" :value="t('staff_reports.roles')" />
                        <!-- <select id="roles" class="select2 form-select" multiple tabindex="7">
                            <option
                                v-for="(role, index) in roleOptions"
                                :key="index"
                                :value="role.value"
                            >
                                {{ useTrans(`page.roles.${role.value}`) }}
                            </option>
                        </select> -->
                        <p v-if="rolesLoading" class="text-muted">{{ roleSelectionLabels.loading }}</p>
                        <p v-else-if="scopedRoleSelection && !form.gym_id" class="text-muted">{{ roleSelectionLabels.choose_gym }}</p>
                        <MultiSelect
                            :key="roleSelectionKey"
                            :disabled="roleSelectionBlocked"
                            v-model="form.roles"
                            :options="roleOptions"
                            :placeholder="t('operations.select_roles')"
                        />
                        <InputError class="mt-2" :message="form.errors.roles" />
                        <button v-if="scopedRoleSelection && form.gym_id && !form.role_publication && !rolesLoading"
                            type="button" class="btn btn-label-secondary mt-2" @click="reloadRoles">
                            {{ roleSelectionLabels.retry }}
                        </button>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">{{ t('status.active') }}</label>
                        <div class="form-check form-switch">
                            <input
                                class="form-check-input"
                                type="checkbox"
                                id="flexSwitchCheckChecked"
                                v-model="form.active"
                            >
                        </div>
                    </div>
                </div>

                <hr class="my-6 mx-n6">
                <h6>{{ t('operations.2_personal_details') }}</h6>
                <div class="row g-6">
                    <div class="col-md-6">
                        <InputLabel for="passport_number" class="form-label" :value="t('operations.passport_number_id')" />
                        <TextInput id="passport_number" type="text" class="form-control" v-model="form.passport_number" tabindex="9" placeholder="AB547896 / 005423587" />
                        <InputError :message="form.errors.passport_number" />
                    </div>
                    <div class="col-md-6">
                        <InputLabel for="passport_expire_at" class="form-label" :value="t('operations.passport_expiry_date')" />
                        <TextInput id="passport_expire_at" type="date" class="form-control" v-model="form.passport_expire_at" tabindex="10" />
                        <InputError :message="form.errors.passport_expire_at" />
                    </div>
                    <div class="col-md-6">
                        <InputLabel for="birth_date" class="form-label" :value="t('filter.birth_date')" />
                        <TextInput id="birth_date" type="date" class="form-control" v-model="form.birth_date" tabindex="12" />
                        <InputError :message="form.errors.birth_date" />
                    </div>
                    <div class="col-md-6">
                        <InputLabel for="image" class="form-label" :value="t('operations.profile_image')" />
                        <input
                            id="image"
                            type="file"
                            class="form-control"
                            accept="image/*"
                            @change="onImageChange"
                        >
                        <InputError :message="form.errors.image" />
                        <div v-if="imagePreview" class="mt-3">
                            <img :src="imagePreview" :alt="t('ui.preview')" class="user-image-preview">
                        </div>
                    </div>
                </div>

                <div class="pt-6 d-flex justify-content-end gap-2">
                    <PrimaryButton :class="{ 'opacity-25': form.processing }" :disabled="form.processing || roleSelectionBlocked">
                        {{ t('common.save') }}
                    </PrimaryButton>
                    <button type="reset" class="btn btn-label-secondary waves-effect">{{ t('confirm.cancel') }}</button>
                </div>
            </form>
        </div>
    </Index>
</template>
<style scoped>

.select2-container {
    width: 100% !important;
}

.user-image-preview {
    border-radius: 12px;
    height: 120px;
    object-fit: cover;
    width: 120px;
}

</style>
