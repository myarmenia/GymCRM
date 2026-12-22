import { computed, onBeforeUnmount, ref, watch } from 'vue';
import axios from 'axios';
import { createGymRoleLoader } from '../utils/staffRoleSelection.js';

export function useStaffRoleSelection(props, form, locale) {
    const scopedRoles = ref(props.roles ?? []);
    const rolesLoading = ref(false);
    if (props.scopedRoleSelection) {
        form.role_publication = props.rolePublication ?? null;
        form.gym_id = props.staffGymId ?? form.gym_id;
        form.roles = [...(props.selectedRoleNames ?? [])];
    }
    const loader = createGymRoleLoader(async (gymId) => {
        const response = await axios.get(route('user.role-options', { locale }), {
            params: { gym_id: gymId, user_id: props.user?.id },
        });
        return response.data;
    }, {
        reset() {
            scopedRoles.value = [];
            form.roles = [];
            form.role_publication = null;
            form.clearErrors('roles');
        },
        loaded(options) {
            scopedRoles.value = options.roles;
            form.role_publication = options.rolePublication;
            if (props.user) {
                form.roles = [...(options.selectedRoleNames ?? [])];
                form.staff_version = options.staffVersion ?? form.staff_version;
            }
        },
        failed() { form.setError('roles', props.roleSelectionLabels.load_failed); },
        loading(value) { rolesLoading.value = value; },
    });
    watch(() => form.gym_id, (gymId) => {
        if (props.scopedRoleSelection) loader.load(gymId);
    });
    onBeforeUnmount(() => loader.cancel());

    return {
        availableRoles: computed(() => props.scopedRoleSelection ? scopedRoles.value : (props.roles ?? [])),
        rolesLoading,
        roleSelectionBlocked: computed(() => props.scopedRoleSelection && (rolesLoading.value || !form.role_publication)),
        roleSelectionKey: computed(() => props.scopedRoleSelection ? `${form.gym_id}:${form.role_publication}` : 'legacy'),
        reloadRoles: () => loader.load(form.gym_id),
    };
}
