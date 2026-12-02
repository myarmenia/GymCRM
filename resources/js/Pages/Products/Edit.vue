<script setup>
import { translate } from '/resources/js/trans'
import { usePage as useTranslationPage } from '@inertiajs/vue3'
import { computed, ref } from "vue";
import { Head, useForm, usePage } from "@inertiajs/vue3";
import AppLayout from "@/Layouts/Index.vue";

const translationPage = useTranslationPage()
const t = (key, replacements = {}) => translate(translationPage.props.translations, 'app.' + key, replacements)

const props = defineProps({
    product: { type: Object, required: true },
    langs: { type: Array, default: null },
});

const page = usePage();
const currentLocale = page.props.locale ?? "en";
const availableLangs = computed(() =>
    Array.isArray(props.langs) && props.langs.length ? props.langs : ["hy"],
);
const firstWarehouseStock = computed(() => props.product.warehouse_stocks?.[0] ?? null);
const isSalesWarehouse = computed(() => firstWarehouseStock.value?.warehouse?.type === "cashier");
const displayName = (item) =>
    item?.translations?.find((translation) => translation.locale === currentLocale)?.name
    ?? item?.translations?.[0]?.name
    ?? item?.name
    ?? "-";
const getTranslationValue = (locale, key) =>
    props.product.translations?.find((item) => item.locale === locale)?.[key] ?? "";

const form = useForm({
    name: Object.fromEntries(
        availableLangs.value.map((code) => [code, getTranslationValue(code, "name")]),
    ),
    description: Object.fromEntries(
        availableLangs.value.map((code) => [code, getTranslationValue(code, "description")]),
    ),
    sku: props.product.sku ?? "",
    barcode: props.product.barcode ?? "",
    adg_code: props.product.adg_code ?? "",
    min_stock_alert: props.product.min_stock_alert ?? 0,
    image: null,
    status: Boolean(props.product.status),
    _method: "PUT",
});

const imagePreview = ref(props.product.spitak_image_url ?? (
    props.product.image ? '/storage/' + props.product.image : null
));
const handleImageUpload = (event) => {
    const file = event.target.files[0];
    if (!file) return;
    form.image = file;
    imagePreview.value = URL.createObjectURL(file);
};

const submit = () => {
    form.clearErrors("image");
    if (form.image && !form.image.type?.startsWith("image/")) {
        form.setError("image", "The image field must be an image.");
        return;
    }
    form.post(
        route("products.update", { locale: currentLocale, id: props.product.id }),
        { forceFormData: true },
    );
};
</script>

<template>
    <Head :title="t('inventory.edit_product')" />
    <AppLayout>
        <div class="card">
            <div class="card-header">
                <h5>{{ t('inventory.edit_product') }}</h5>
            </div>

            <div class="card-body">
                <form @submit.prevent="submit">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">{{ t('people.category') }}</label>
                            <div class="form-control bg-light">{{ displayName(product.category) }}</div>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label">{{ t('inventory.subcategory') }}</label>
                            <div class="form-control bg-light">{{ displayName(product.sub_category) }}</div>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label">{{ t('inventory.unit_of_measure') }}</label>
                            <div class="form-control bg-light">{{ product.measurement_unit?.name ?? "-" }}</div>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label">{{ t('inventory.warehouse') }}</label>
                            <div class="form-control bg-light">{{ firstWarehouseStock?.warehouse?.name ?? "-" }}</div>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label">{{ t('inventory.adg_code') }}</label>
                            <input v-model="form.adg_code" type="text" inputmode="decimal" :required="isSalesWarehouse" class="form-control" />
                            <div class="text-danger">{{ form.errors.adg_code }}</div>
                        </div>

                        <div class="col-md-4 mb-3">
                            <label class="form-label">{{ t('inventory.quantity') }}</label>
                            <div class="form-control bg-light">{{ firstWarehouseStock?.quantity ?? 0 }}</div>
                        </div>

                        <div class="col-md-4 mb-3">
                            <label class="form-label">{{ t('inventory.reserved_quantity') }}</label>
                            <div class="form-control bg-light">{{ firstWarehouseStock?.reserved_quantity ?? 0 }}</div>
                        </div>

                        <div v-if="product.is_qr_type" class="col-12 mb-3">
                            <label class="form-label">{{ t('inventory.qr_code') }}</label>
                            <div class="row g-2 overflow-auto" style="max-height: 320px">
                                <div v-for="(qr, index) in product.qr_codes ?? []" :key="qr.id" class="col-md-4">
                                    <div class="small text-muted">{{ t('inventory.qr_code') }} #{{ index + 1 }}</div>
                                    <div class="form-control bg-light text-break">{{ qr.code }}</div>
                                </div>
                            </div>
                            <div v-if="!product.qr_codes?.length" class="text-muted">-</div>
                        </div>

                        <template
                            v-for="code in availableLangs"
                            :key="code"
                        >
                            <div class="col-12 mt-2">
                                <h6 class="fw-semibold">
                                    {{ code.toUpperCase() }}
                                </h6>
                            </div>

                            <div class="col-md-6 mb-3">
                                <label class="form-label">
                                    {{ t('inventory.name') }}
                                    ({{ code.toUpperCase() }})
                                </label>

                                <input
                                    v-model="form.name[code]"
                                    type="text"
                                    class="form-control"
                                    :placeholder="t('inventory.name')"
                                />

                                <div class="text-danger">
                                    {{ form.errors[`name.${code}`] }}
                                </div>
                            </div>

                            <div class="col-md-12 mb-3">
                                <label class="form-label">
                                    {{ t('inventory.description') }}
                                    ({{ code.toUpperCase() }})
                                </label>

                                <textarea
                                    v-model="form.description[code]"
                                    class="form-control"
                                    rows="3"
                                ></textarea>

                                <div class="text-danger">
                                    {{ form.errors[`description.${code}`] }}
                                </div>
                            </div>
                        </template>

                        <div class="col-md-6 mb-3">
                            <label class="form-label">SKU</label>
                            <input
                                v-model="form.sku"
                                type="text"
                                class="form-control"
                            />
                            <div class="text-danger">
                                {{ form.errors.sku }}
                            </div>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label">{{ t('logs.barcode') }}</label>
                            <input
                                v-model="form.barcode"
                                type="text"
                                class="form-control"
                            />
                            <div class="text-danger">
                                {{ form.errors.barcode }}
                            </div>
                        </div>

                        <div class="col-md-4 mb-3">
                            <label class="form-label">{{ t('inventory.purchase_price') }}</label>
                            <div class="form-control bg-light">{{ product.default_purchase_price ?? 0 }}</div>
                        </div>

                        <div class="col-md-4 mb-3">
                            <label class="form-label">{{ t('inventory.sale_price') }}</label>
                            <div class="form-control bg-light">{{ product.default_sale_price ?? "-" }}</div>
                        </div>

                        <div class="col-md-4 mb-3">
                            <label class="form-label">{{ t('inventory.low_stock_warning') }}</label>
                            <input
                                v-model="form.min_stock_alert"
                                type="number"
                                step="1"
                                class="form-control"
                                @wheel.prevent
                            />
                            <div class="text-danger">
                                {{ form.errors.min_stock_alert }}
                            </div>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label">{{ t('inventory.product_image') }}</label>

                            <input
                                type="file"
                                class="form-control"
                                accept="image/*"
                                @change="handleImageUpload"
                            />

                            <div class="text-danger">
                                {{ form.errors.image }}
                            </div>

                            <div v-if="imagePreview" class="mt-3">
                                <img
                                    :src="imagePreview"
                                    :alt="t('ui.preview')"
                                    class="img-fluid rounded border"
                                    style="max-height: 200px"
                                />
                            </div>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label">{{ t('status.status') }}</label>
                            <select v-model="form.status" class="form-control">
                                <option :value="true">{{ t('inventory.next') }}</option>
                                <option :value="false">{{ t('inventory.inactive') }}</option>
                            </select>

                            <div class="text-danger">
                                {{ form.errors.status }}
                            </div>
                        </div>
                    </div>
                    <div class="d-flex justify-content-end mt-4">

                    <button
                        class="btn btn-primary"
                        type="submit"
                        :disabled="form.processing"
                    >
                        {{ t('people.update') }}
                    </button>
                    </div>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
