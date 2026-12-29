<script setup>
import { computed } from "vue";
import { usePage } from "@inertiajs/vue3";
import InputError from "@/Components/InputError.vue";
import MultiSelect from "@/Components/MultiSelect.vue";
import { translate } from "/resources/js/trans";

const props = defineProps({
    modelValue: { type: Array, required: true },
    sellers: { type: Array, required: true },
    errors: { type: Object, required: true },
    usesLegacyRules: Boolean,
});

const emit = defineEmits(["update:modelValue"]);
const page = usePage();
const t = (key) => translate(page.props.translations, "app.membership." + key);

const options = computed(() => props.sellers.map((seller) => {
    const roleNames = seller.roles.map((role) => translate(page.props.translations, "app.roles." + role));
    const name = [seller.name, seller.surname].filter(Boolean).join(" ");

    return { value: seller.uuid, label: name + " (" + roleNames.join(", ") + ")" };
}));

const error = computed(() => props.errors.allowed_seller_uuids
    ?? Object.entries(props.errors).find(([key]) => key.startsWith("allowed_seller_uuids."))?.[1]);
</script>

<template>
    <fieldset class="mt-4">
        <legend class="form-label">{{ t("allowed_sellers") }}</legend>
        <MultiSelect
            :model-value="modelValue"
            :options="options"
            :placeholder="t('select_sellers')"
            @update:model-value="emit('update:modelValue', $event)"
        />
        <p class="form-text mb-0">{{ t("seller_selection_help") }}</p>
        <template v-if="usesLegacyRules">
            <p class="form-text mb-0">{{ t("legacy_seller_selection") }}</p>
            <button type="button" class="btn btn-link px-0" @click="emit('update:modelValue', [])">
                {{ t("block_sales_for_both_roles") }}
            </button>
        </template>
        <InputError :message="error" />
    </fieldset>
</template>
