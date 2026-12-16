<script setup>
import { translate } from '/resources/js/trans'
import { usePage as useTranslationPage } from '@inertiajs/vue3'
import { Head, useForm, usePage } from "@inertiajs/vue3";
import AppLayout from "@/Layouts/Index.vue";
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from "vue";
import axios from "axios";

const translationPage = useTranslationPage()
const t = (key, replacements = {}) => translate(translationPage.props.translations, `app.${key}`, replacements)

const props = defineProps({
    products: {
        type: Array,
        default: () => [],
    },
});

const page = usePage();
const currentLocale = page.props.locale ?? "en";
const productRow = product => ({
        id: product.id,
        name: product.translations[0]?.name ?? product.sku,
        measurement_unit: product.measurement_unit?.name ?? "—",
        default_purchase_price: product.default_purchase_price,
        default_sale_price: product.default_sale_price,
        available_quantity: Number(product.warehouse_stocks[0]?.quantity ?? 0) +
            (product.is_qr_type ? 0 : Number(product.warehouse_stocks[0]?.reserved_quantity ?? 0)),
        is_qr_type: Boolean(product.is_qr_type),
        qr_codes: [],
        quantity: "",
        description: "",
        purchase_price: 0,
        sale_price: 0,
    });
const form = useForm({
    products: props.products.map(productRow),
});

const search = ref("");
const options = ref([]);
const selectedId = ref("");
const lookupBusy = ref(false);
const lookupError = ref("");
const selectableOptions = computed(() => options.value.filter(product => !form.products.some(row => row.id === product.id)));
let lookupSequence = 0;
let searchTimer;
const loadProducts = async () => {
    const sequence = ++lookupSequence;
    lookupBusy.value = true;
    lookupError.value = "";
    try {
        const response = await axios.get(route("product-consumptions.lookup", { locale: currentLocale }), { params: { search: search.value } });
        if (sequence !== lookupSequence) return;
        options.value = response.data;
        selectedId.value = "";
    } catch {
        if (sequence === lookupSequence) lookupError.value = t("inventory.product_lookup_failed");
    } finally {
        if (sequence === lookupSequence) lookupBusy.value = false;
    }
};
const addProduct = () => {
    const product = selectableOptions.value.find(product => Number(product.id) === Number(selectedId.value));
    if (product) form.products.push(productRow(product));
    selectedId.value = "";
};
watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(loadProducts, 250);
});
onMounted(loadProducts);
onBeforeUnmount(() => { clearTimeout(searchTimer); lookupSequence++; });

const isInvalidQuantity = (product) => {
    return (
        Number(product.quantity) > Number(product.available_quantity) ||
        Number(product.quantity) <= 0 ||
        (product.is_qr_type && (
            !Number.isInteger(Number(product.quantity)) ||
            product.qr_codes.length !== Number(product.quantity) ||
            product.qr_codes.some((code) => !String(code).trim()) ||
            new Set(product.qr_codes.map((code) => String(code).trim())).size !== product.qr_codes.length
        ))
    );
};

const hasInvalidProducts = () => {
    return !form.products.length || form.products.some((product) => isInvalidQuantity(product));
};

const calculatePrices = (product) => {
    const quantity = Number(product.quantity) || 0;
    if (product.is_qr_type) {
        product.qr_codes = Array.from({ length: Math.max(0, Math.trunc(quantity)) }, (_, index) => product.qr_codes[index] ?? "");
        nextTick(() => document.querySelector(`[data-consumption-qr="${product.id}-0"]`)?.focus());
    }

    product.purchase_price =
        quantity * Number(product.default_purchase_price || 0);

    product.sale_price = quantity * Number(product.default_sale_price || 0);
};

const focusNextQr = (product, index) => {
    if (!String(product.qr_codes[index] ?? "").trim()) return;
    nextTick(() => document.querySelector(`[data-consumption-qr="${product.id}-${index + 1}"]`)?.focus());
};

const submit = () => {
    if (hasInvalidProducts()) return;

    form.post(route("product-consumptions.store", { locale: currentLocale }));
};
</script>

<template>
    <Head :title="t('sidebar.product_consumption')" />
    <AppLayout>
        <div class="card">
            <div class="card-header">
                <h5 class="mb-0">{{ t('sidebar.product_consumption') }}</h5>
            </div>

            <div class="card-body">
                <div class="row g-2 mb-3">
                    <div class="col-md-5">
                        <input v-model="search" class="form-control" :aria-label="t('inventory.search_by_product_name')" :placeholder="t('inventory.search_by_product_name')" />
                    </div>
                    <div class="col-md-5">
                        <select v-model="selectedId" class="form-select" :disabled="lookupBusy" :aria-label="t('inventory.select_product_for_consumption')">
                            <option value="">{{ t('inventory.select_product_for_consumption') }}</option>
                            <option v-for="product in selectableOptions" :key="product.id" :value="product.id">{{ product.translations[0]?.name ?? product.sku }} — {{ product.sku }}</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button type="button" class="btn btn-outline-primary" :disabled="lookupBusy || !selectedId" @click="addProduct">{{ t('inventory.add_product') }}</button>
                    </div>
                    <div v-if="lookupError" class="text-danger" role="alert">{{ lookupError }}</div>
                </div>
                <form @submit.prevent="submit">
                    <div class="table-responsive">
                        <table class="table table-bordered align-middle">
                            <thead class="table-light">
                                <tr>
                                    <th>{{ t('inventory.product') }}</th>
                                    <th>{{ t('inventory.unit_of_measure') }}</th>
                                    <th>{{ t('inventory.available_quantity') }}</th>
                                    <th>{{ t('inventory.consumption_quantity') }}</th>
                                    <th>{{ t('people.description') }}</th>
                                    <th>{{ t('inventory.at_purchase_price') }}</th>
                                    <th>{{ t('inventory.at_sale_price') }}</th>
                                    <th>{{ t('people.action') }}</th>
                                </tr>
                            </thead>

                            <tbody>
                                <tr
                                    v-for="(product, index) in form.products"
                                    :key="product.id"
                                >
                                    <td>{{ product.name }}</td>

                                    <td>{{ product.measurement_unit }}</td>

                                    <td>{{ product.available_quantity }}</td>

                                    <td>
                                        <input
                                            v-model="product.quantity"
                                            type="number"
                                            step="1"
                                            min="0"
                                            class="form-control"
                                            :max="product.available_quantity"
                                            :placeholder="t('ui.enter_quantity')"
                                            @input="calculatePrices(product)"
                                            @wheel.prevent
                                        />

                                        <div
                                            v-if="
                                                Number(product.quantity) >
                                                Number(
                                                    product.available_quantity,
                                                )
                                            "
                                            class="text-danger mt-1 small"
                                        >
                                            {{ t('inventory.quantity_exceeds_stock') }}
                                        </div>

                                        <div
                                            v-if="
                                                product.quantity !== '' &&
                                                Number(product.quantity) <= 0
                                            "
                                            class="text-danger mt-1 small"
                                        >
                                            {{ t('inventory.quantity_must_be_greater_than_0') }}
                                        </div>

                                        <div class="text-danger mt-1 small">
                                            {{
                                                form.errors[
                                                    `products.${index}.quantity`
                                                ]
                                            }}
                                        </div>
                                        <div v-if="product.is_qr_type" class="mt-2">
                                            <div class="small fw-semibold mb-1">{{ t('inventory.scan_qr_for_consumption') }}</div>
                                            <input
                                                v-for="(_, qrIndex) in product.qr_codes"
                                                :key="qrIndex"
                                                v-model="product.qr_codes[qrIndex]"
                                                :data-consumption-qr="`${product.id}-${qrIndex}`"
                                                class="form-control form-control-sm mb-1"
                                                :placeholder="`${t('inventory.qr_code')} ${qrIndex + 1}`"
                                                autocomplete="off"
                                                @keydown.enter.prevent="focusNextQr(product, qrIndex)"
                                                @change="focusNextQr(product, qrIndex)"
                                            />
                                            <div class="text-danger small">{{ form.errors[`products.${index}.qr_codes`] }}</div>
                                        </div>
                                    </td>

                                    <td>
                                        <textarea
                                            v-model="product.description"
                                            class="form-control"
                                            rows="2"
                                            :placeholder="t('people.description')"
                                        ></textarea>

                                        <div class="text-danger mt-1 small">
                                            {{
                                                form.errors[
                                                    `products.${index}.description`
                                                ]
                                            }}
                                        </div>
                                    </td>

                                    <td>
                                        {{ product.purchase_price ?? 0 }}
                                    </td>

                                    <td>
                                        {{ product.sale_price ?? 0 }}
                                    </td>
                                    <td>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="form.processing" :aria-label="t('action.delete')" @click="form.products.splice(index, 1)"><i class="icon-base ti tabler-x"></i></button>
                                    </td>
                                </tr>

                                <tr v-if="!form.products.length">
                                    <td colspan="8" class="text-center">
                                        {{ t('inventory.no_products_selected') }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div v-if="form.errors.products" class="text-danger mt-2">
                        {{ form.errors.products }}
                    </div>

                    <button
                        type="submit"
                        class="btn btn-primary mt-3"
                        :disabled="form.processing || hasInvalidProducts()"
                    >
                        {{ t('inventory.save_consumption') }}
                    </button>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
