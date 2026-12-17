<script setup>
import { translate } from '/resources/js/trans'
import { usePage as useTranslationPage } from '@inertiajs/vue3'
import { Head, router, usePage } from "@inertiajs/vue3";
import axios from "axios";
import { printHdmReceipt } from "@/composables/useHdmPrint";
import { computed, nextTick, ref, watch } from "vue";
import AppLayout from "@/Layouts/Index.vue";
import Pagination from "@/Components/Pagination.vue";

const translationPage = useTranslationPage()
const t = (key, replacements = {}) => translate(translationPage.props.translations, `app.${key}`, replacements)

const props = defineProps({
    products: Object,
    filters: {
        type: Object,
        default: () => ({}),
    },
    peoples: {
        type: [Array, Object],
        default: () => [],
    },
    categories: {
        type: [Array, Object],
        default: () => [],
    },
    warehouses: {
        type: [Array, Object],
        default: () => [],
    },
    paymentMethods: {
        type: [Array, Object],
        default: () => [],
    },
    gateway: {
        type: Object,
        default: () => ({}),
    },
});

const page = usePage();
const canSell = computed(() => page.props.purchaseCapabilities?.sell ?? true);
const currentLocale = page.props.locale ?? "en";

const cloneProducts = (products = []) => {
    return JSON.parse(JSON.stringify(products ?? []));
};

const productsData = ref(cloneProducts(props.products?.data ?? []));
const cart = ref([]);
const selectedPersonId = ref("");
const step = ref("cart");
const discountPercent = ref(0);
const cashReceived = ref("");
const cardTypeId = ref("");
const paymentMethodId = ref(
    (props.paymentMethods?.data ?? props.paymentMethods ?? []).find(
        (method) => method.slug === "cash",
    )?.id ?? "",
);
const errors = ref("");
const success = ref("");
const warning = ref("");
const isSubmitting = ref(false);
const isHdm = ref(false);
const hdmProcessedExternally = ref(false);

const name = ref(props.filters?.name ?? "");
const categoryId = ref(props.filters?.category_id ?? "");
const subCategoryId = ref(props.filters?.sub_category_id ?? "");
const warehouseId = ref(props.filters?.warehouse_id ?? "");

watch(
    () => props.products?.data,
    (newProducts) => {
        productsData.value = cloneProducts(newProducts ?? []);
    },
    { deep: true },
);

watch(
    () => props.filters,
    (newFilters) => {
        name.value = newFilters?.name ?? "";
        categoryId.value = newFilters?.category_id ?? "";
        subCategoryId.value = newFilters?.sub_category_id ?? "";
        warehouseId.value = newFilters?.warehouse_id ?? "";
    },
    { deep: true },
);

watch(categoryId, () => {
    subCategoryId.value = "";
});

watch(paymentMethodId, () => {
    cardTypeId.value = "";

    if (!isCashPayment.value) {
        cashReceived.value = "";
    }
});

watch(discountPercent, (value) => {
    const normalized = clampDiscount(value);

    if (normalized !== Number(value || 0)) {
        discountPercent.value = normalized;
    }
});

const paginationLinks = computed(() => props.products?.links ?? []);
const localPeople = computed(() => props.peoples?.data ?? props.peoples ?? []);
const localCategories = computed(
    () => props.categories?.data ?? props.categories ?? [],
);
const localWarehouses = computed(
    () => props.warehouses?.data ?? props.warehouses ?? [],
);
const localPaymentMethods = computed(
    () => props.paymentMethods?.data ?? props.paymentMethods ?? [],
);
const selectedPaymentMethod = computed(() =>
    localPaymentMethods.value.find(
        (method) => Number(method.id) === Number(paymentMethodId.value),
    ),
);
const isCashPayment = computed(
    () => selectedPaymentMethod.value?.slug === "cash",
);
const availableCardTypes = computed(
    () =>
        selectedPaymentMethod.value?.card_types ??
        selectedPaymentMethod.value?.cardTypes ??
        [],
);
const requiresCardType = computed(
    () => availableCardTypes.value.length > 0,
);

const translatedPaymentMethodName = (method) => {
    return (
        method?.translations?.find(
            (translation) => translation.locale === currentLocale,
        )?.name ??
        method?.name ??
        method?.slug ??
        "-"
    );
};

const paymentMethodIcon = (method) => {
    if (method?.slug === "cash") return "tabler-cash";
    if (method?.slug === "card") return "tabler-credit-card";

    return "tabler-building-bank";
};

const selectedCategory = computed(() => {
    return localCategories.value.find(
        (category) => Number(category.id) === Number(categoryId.value),
    );
});

const filteredSubCategories = computed(() => {
    return getCategoryChildren(selectedCategory.value);
});

const subtotal = computed(() => {
    return cart.value.reduce((sum, item) => {
        return sum + Number(item.price) * Number(item.quantity);
    }, 0);
});

const totalQuantity = computed(() => {
    return cart.value.reduce((sum, item) => sum + Number(item.quantity), 0);
});

const discountAmount = computed(() => {
    return (subtotal.value * clampDiscount(discountPercent.value)) / 100;
});

const payableTotal = computed(() => {
    return Math.max(subtotal.value - discountAmount.value, 0);
});

const changeAmount = computed(() => {
    if (!isCashPayment.value) {
        return 0;
    }

    const cash = Number(cashReceived.value || 0);

    return Math.max(cash - payableTotal.value, 0);
});

const canFinishSale = computed(() => {
    if (!canSell.value || !cart.value.length || isSubmitting.value) {
        return false;
    }

    if (isCashPayment.value) {
        return Number(cashReceived.value || 0) >= payableTotal.value;
    }

    if (requiresCardType.value && !cardTypeId.value) {
        return false;
    }

    return true;
});

const getCategoryChildren = (category) => {
    return category?.subcategories ?? category?.children ?? [];
};

const getProductStock = (product) => {
    return product?.warehouse_stocks?.[0] ?? product?.warehouseStocks?.[0] ?? null;
};

const getProductName = (product) => {
    return product?.translations?.[0]?.name ?? product?.name ?? "-";
};

const getProductImage = (product) => {
    if (product?.image_url) {
        return product.image_url;
    }

    if (product?.image) {
        return `/storage/${product.image}`;
    }

    return null;
};

const getProductQuantity = (product) => {
    return Number(getProductStock(product)?.quantity ?? product?.quantity ?? 0);
};

const getProductReservedQuantity = (product) => {
    return Number(getProductStock(product)?.reserved_quantity ?? 0);
};

const getAvailableQuantity = (product) => {
    return Math.max(getProductQuantity(product), 0);
};

const getSalePrice = (product) => {
    return Number(product?.default_sale_price ?? product?.sale_price ?? 0);
};

const isProductOutOfStock = (product) => {
    return getAvailableQuantity(product) <= 0;
};

const isProductLowStock = (product) => {
    const availableQuantity = getAvailableQuantity(product);
    const minStockAlert = Number(product?.min_stock_alert ?? 0);

    return (
        availableQuantity > 0 &&
        minStockAlert > 0 &&
        availableQuantity <= minStockAlert
    );
};

const findCartItem = (productId) => {
    return cart.value.find(
        (item) => Number(item.productId) === Number(productId),
    );
};

const getCartItemTotal = (item) => {
    return Number(item.price) * Number(item.quantity);
};

const formatMoney = (value) => {
    const locale = translationPage.props.lang ?? translationPage.props.locale ?? 'hy'
    return `${Number(value || 0).toLocaleString({ hy: 'hy-AM', en: 'en-US', ru: 'ru-RU' }[locale] ?? 'hy-AM')} ֏`;
};

const setError = (message) => {
    errors.value = message;
    success.value = "";
    warning.value = "";
};

const clearMessages = () => {
    errors.value = "";
    success.value = "";
    warning.value = "";
};

const clampDiscount = (value) => {
    const numericValue = Number(value || 0);

    if (numericValue <= 0 || Number.isNaN(numericValue)) {
        return 0;
    }

    return Math.min(numericValue, 100);
};

const resetOrderState = ({ clearSuccess = true } = {}) => {
    selectedPersonId.value = "";
    step.value = "cart";
    discountPercent.value = 0;
    cashReceived.value = "";
    cardTypeId.value = "";
    isHdm.value = false;
    hdmProcessedExternally.value = false;
    paymentMethodId.value =
        localPaymentMethods.value.find((method) => method.slug === "cash")
            ?.id ?? "";
    errors.value = "";

    if (clearSuccess) {
        success.value = "";
        warning.value = "";
    }
};

const clearCart = ({ clearSuccess = true } = {}) => {
    cart.value = [];
    resetOrderState({ clearSuccess });
};

const validateQuantity = (item, showLimitError = true) => {
    const availableQuantity = Math.max(Number(item.availableQuantity || 0), 0);
    let quantity = Number(item.quantity);

    if (!quantity || quantity < 1) {
        quantity = 1;
    }

    if (availableQuantity <= 0) {
        quantity = 1;
    }

    if (quantity > availableQuantity && availableQuantity > 0) {
        quantity = availableQuantity;

        if (showLimitError) {
            setError(t('inventory.quantity_cannot_exceed_the_available_warehouse_stock'));
        }
    }

    item.quantity = quantity;
    syncQrInputs(item);
};

const syncQrInputs = (item) => {
    if (item.isQrType) {
        const count = Math.max(0, Math.trunc(Number(item.quantity) || 0));
        item.qr_codes = Array.from({ length: count }, (_, index) => item.qr_codes[index] ?? "");
        nextTick(() => document.querySelector(`[data-sale-qr="${item.productId}-${item.qr_codes.findIndex((code) => !String(code).trim())}"]`)?.focus());
    }
};

const focusNextQr = (item, index) => {
    if (!String(item.qr_codes[index] ?? "").trim()) return;
    nextTick(() => {
        const next = document.querySelector(`[data-sale-qr="${item.productId}-${index + 1}"]`);
        next?.focus();
    });
};

const addToCart = (product) => {
    if (!canSell.value) return;
    const availableQuantity = getAvailableQuantity(product);

    if (availableQuantity <= 0) {
        setError(t('inventory.the_product_is_not_available_in_the_warehouse'));
        return;
    }

    errors.value = "";
    success.value = "";
    step.value = "cart";

    const existingItem = findCartItem(product.id);

    if (existingItem) {
        existingItem.availableQuantity = availableQuantity;

        if (existingItem.quantity >= availableQuantity) {
            setError(t('inventory.there_is_not_enough_stock_in_the_warehouse'));
            return;
        }

        existingItem.quantity += 1;
        syncQrInputs(existingItem);
        return;
    }

    cart.value.push({
        productId: product.id,
        name: getProductName(product),
        image: getProductImage(product),
        price: getSalePrice(product),
        quantity: 1,
        isQrType: Boolean(product?.is_qr_type),
        qr_codes: product?.is_qr_type ? [""] : [],
        availableQuantity,
        sku: product?.sku ?? "",
    });
    if (product?.is_qr_type) {
        nextTick(() => document.querySelector(`[data-sale-qr="${product.id}-0"]`)?.focus());
    }
};

const increaseQuantity = (item) => {
    if (Number(item.quantity) >= Number(item.availableQuantity)) {
        setError(t('inventory.there_is_not_enough_stock_in_the_warehouse'));
        return;
    }

    errors.value = "";
    item.quantity += 1;
    syncQrInputs(item);
};

const decreaseQuantity = (item) => {
    item.quantity = Math.max(Number(item.quantity) - 1, 1);
    syncQrInputs(item);
    errors.value = "";
};

const updateQuantity = (item) => {
    errors.value = "";
    validateQuantity(item, true);
};

const removeFromCart = (productId) => {
    cart.value = cart.value.filter(
        (item) => Number(item.productId) !== Number(productId),
    );

    if (!cart.value.length) {
        resetOrderState();
    }
};

const goToPayment = () => {
    clearMessages();

    if (!cart.value.length) {
        setError(t('inventory.add_at_least_one_product'));
        return;
    }

    step.value = "payment";
};

const setDiscount = (percent) => {
    discountPercent.value = clampDiscount(percent);
    errors.value = "";
};

const getFilterRoute = () => {
    if (typeof route === "function" && route().current?.("purchase.index")) {
        return route("purchase.index", { locale: currentLocale });
    }

    return route("products.index", { locale: currentLocale });
};

const search = () => {
    const params = {};

    if (name.value?.trim()) {
        const query = name.value.trim();

        params.name = query;

        if (typeof route === "function" && route().current?.("purchase.index")) {
            params.search = query;
        }
    }

    if (warehouseId.value) {
        params.warehouse_id = warehouseId.value;
    }

    if (categoryId.value) {
        params.category_id = categoryId.value;
    }

    if (subCategoryId.value) {
        params.sub_category_id = subCategoryId.value;
    }

    router.get(getFilterRoute(), params, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
};

const resetFilters = () => {
    name.value = "";
    categoryId.value = "";
    subCategoryId.value = "";
    warehouseId.value = "";

    router.get(getFilterRoute(), {}, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
};

const getFirstServerError = (serverErrors) => {
    for (const value of Object.values(serverErrors ?? {})) {
        if (Array.isArray(value) && value.length) {
            return value[0];
        }

        if (typeof value === "string" && value.trim()) {
            return value;
        }
    }

    return "";
};

const finishSale = async () => {
    if (!canSell.value) return;
    clearMessages();

    if (!cart.value.length) {
        setError(t('inventory.add_at_least_one_product'));
        return;
    }

    discountPercent.value = clampDiscount(discountPercent.value);

    if (
        isCashPayment.value &&
        Number(cashReceived.value || 0) < payableTotal.value
    ) {
        setError(t('inventory.the_cash_received_must_cover_the_amount_due'));
        return;
    }

    if (requiresCardType.value && !cardTypeId.value) {
        setError(t('inventory.select_card_type'));
        return;
    }

    for (const item of cart.value.filter((entry) => entry.isQrType)) {
        const codes = item.qr_codes.map((code) => String(code).trim());
        if (codes.length !== Number(item.quantity) || codes.some((code) => !code) || new Set(codes).size !== codes.length) {
            setError(t('inventory.scan_each_unit_qr'));
            return;
        }
    }

    const soldItems = cart.value.map((item) => ({
        product_id: item.productId,
        quantity: Number(item.quantity),
        price: Number(item.price),
        total: getCartItemTotal(item),
        qr_codes: item.isQrType ? item.qr_codes.map((code) => String(code).trim()) : [],
    }));

    isSubmitting.value = true;
    try {
        const response = await axios.post(
            route("purchase.sell", { locale: currentLocale }),
            {
            is_hdm: isHdm.value,
            hdm_processed_externally: isHdm.value && hdmProcessedExternally.value,
            person_id: selectedPersonId.value || null,
            payment_method_id: paymentMethodId.value,
            card_type_id: cardTypeId.value || null,
            discount_percent: clampDiscount(discountPercent.value),
            subtotal: subtotal.value,
            total: payableTotal.value,
            cash_received:
                isCashPayment.value
                    ? Number(cashReceived.value || 0)
                    : 0,
            change_amount:
                isCashPayment.value ? changeAmount.value : 0,
            items: soldItems,
            },
        );
        let message = response.data.purchase_status === 'pending'
            ? t('inventory.purchase_pending_message')
            : t('inventory.sale_completed_successfully');
        let saleStatus = response.data.purchase_status;
        if (response.data.need_print && response.data.print_data) {
            const printed = await printHdmReceipt(response.data.print_data, props.gateway, currentLocale);
            saleStatus = printed.payment_status ?? saleStatus;
            if (printed.payment_status === 'completed') {
                message = t('inventory.sale_completed_successfully');
            } else if (printed.payment_status === 'failed') {
                message = t('inventory.purchase_failed_message');
            }
            if (!printed.success) {
                message += " " + printed.message;
            }
        } else if (response.data.print_error) {
            message += " " + response.data.print_error.message;
        }
        clearCart({ clearSuccess: false });
        if (saleStatus === 'failed') {
            setError(message);
        } else if (saleStatus === 'pending') {
            warning.value = message;
        } else {
            success.value = message;
        }
        router.reload({ only: ["products"], preserveScroll: true, preserveState: true });
    } catch (error) {
        errors.value = getFirstServerError(error.response?.data?.errors)
            || error.response?.data?.message
            || t('inventory.could_not_complete_the_sale');
    } finally {
        isSubmitting.value = false;
    }
};
</script>

<template>
    <Head :title="t('inventory.product_sale')" />

    <AppLayout>
        <div class="purchase-page">
            <div class="card border-0 shadow-sm purchase-shell">
                <div class="card-body p-3 p-xl-4">
                    <div class="row g-4">
                        <div class="col-lg-8">
                            <div class="filters-panel card border-0 shadow-sm mb-4">
                                <div class="card-body p-3 p-md-4">
                                    <div
                                        class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3 mb-3"
                                    >
                                        <div>
                                            <h5 class="mb-1">{{ t('inventory.sales_window') }}</h5>
                                            <p class="text-muted mb-0">
                                                {{ t('inventory.select_a_product_set_the_quantity_and_complete_the_sale') }}
                                            </p>
                                        </div>

                                        <div class="summary-chip-group">
                                            <span class="summary-chip">
                                                <i class="icon-base ti tabler-box"></i>
                                                {{ t('inventory.product_count', { count: productsData.length }) }}
                                            </span>
                                            <span class="summary-chip">
                                                <i class="icon-base ti tabler-shopping-cart"></i>
                                                {{ t('inventory.cart_unit_count', { count: totalQuantity }) }}
                                            </span>
                                        </div>
                                    </div>

                                    <div class="row g-3">
                                        <div class="col-xl-4 col-md-6">
                                            <label class="form-label filter-label">
                                                {{ t('inventory.search_2') }}
                                            </label>
                                            <div class="input-group input-group-merge">
                                                <span class="input-group-text bg-white">
                                                    <i class="icon-base ti tabler-search text-muted"></i>
                                                </span>
                                                <input
                                                    v-model="name"
                                                    type="text"
                                                    class="form-control"
                                                    :placeholder="t('inventory.product_name_or_code')"
                                                    @keyup.enter="search"
                                                />
                                            </div>
                                        </div>

                                        <div class="col-xl-3 col-md-6">
                                            <label class="form-label filter-label">
                                                {{ t('inventory.warehouse') }}
                                            </label>
                                            <select v-model="warehouseId" class="form-select">
                                                <option value="">{{ t('inventory.all_warehouses') }}</option>
                                                <option
                                                    v-for="warehouse in localWarehouses"
                                                    :key="warehouse.id"
                                                    :value="warehouse.id"
                                                >
                                                    {{ warehouse.name ?? "-" }}
                                                </option>
                                            </select>
                                        </div>

                                        <div class="col-xl-2 col-md-6">
                                            <label class="form-label filter-label">
                                                {{ t('people.category') }}
                                            </label>
                                            <select v-model="categoryId" class="form-select">
                                                <option value="">{{ t('common.all') }}</option>
                                                <option
                                                    v-for="category in localCategories"
                                                    :key="category.id"
                                                    :value="category.id"
                                                >
                                                    {{
                                                        category.translations?.[0]?.name ??
                                                        category.name ??
                                                        "-"
                                                    }}
                                                </option>
                                            </select>
                                        </div>

                                        <div class="col-xl-3 col-md-6">
                                            <label class="form-label filter-label">
                                                {{ t('inventory.subcategory') }}
                                            </label>
                                            <select
                                                v-model="subCategoryId"
                                                class="form-select"
                                                :disabled="!categoryId || !filteredSubCategories.length"
                                            >
                                                <option value="">{{ t('inventory.select_subcategory') }}</option>
                                                <option
                                                    v-for="subCategory in filteredSubCategories"
                                                    :key="subCategory.id"
                                                    :value="subCategory.id"
                                                >
                                                    {{
                                                        subCategory.translations?.[0]?.name ??
                                                        subCategory.name ??
                                                        "-"
                                                    }}
                                                </option>
                                            </select>
                                        </div>

                                        <div
                                            class="col-12 d-flex flex-column flex-sm-row justify-content-end gap-2"
                                        >
                                            <button
                                                type="button"
                                                class="btn btn-primary action-btn"
                                                @click="search"
                                            >
                                                <i class="icon-base ti tabler-search me-1"></i>
                                                {{ t('inventory.search') }}
                                            </button>

                                            <button
                                                type="button"
                                                class="btn btn-outline-secondary action-btn"
                                                @click="resetFilters"
                                            >
                                                <i class="icon-base ti tabler-refresh me-1"></i>
                                                {{ t('inventory.clear_filters') }}
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="row g-3">
                                <div
                                    v-for="product in productsData"
                                    :key="product.id"
                                    class="col-xl-4 col-md-6"
                                >
                                    <div
                                        class="product-card card border-0 shadow-sm h-100"
                                        :class="{
                                            'product-card-disabled': isProductOutOfStock(product),
                                            'product-card-low': isProductLowStock(product),
                                        }"
                                    >
                                        <div class="product-card-media">
                                            <img
                                                v-if="getProductImage(product)"
                                                :src="getProductImage(product)"
                                                :alt="getProductName(product)"
                                            />

                                            <div
                                                v-else
                                                class="product-card-placeholder d-flex align-items-center justify-content-center"
                                            >
                                                <i class="icon-base ti tabler-package"></i>
                                            </div>

                                            <div class="product-card-badges">
                                                <span
                                                    class="badge rounded-pill"
                                                    :class="
                                                        isProductOutOfStock(product)
                                                            ? 'bg-label-danger'
                                                            : 'bg-label-success'
                                                    "
                                                >
                                                    {{
                                                        isProductOutOfStock(product)
                                                            ? t('inventory.unavailable')
                                                            : t('inventory.available_units', { count: getAvailableQuantity(product) })
                                                    }}
                                                </span>

                                                <span
                                                    v-if="isProductLowStock(product)"
                                                    class="badge rounded-pill bg-label-warning"
                                                >
                                                    {{ t('inventory.low_stock') }}
                                                </span>
                                            </div>
                                        </div>

                                        <div class="card-body d-flex flex-column">
                                            <div class="mb-2">
                                                <div class="product-title">
                                                    {{ getProductName(product) }}
                                                </div>
                                                <div class="product-sku">
                                                    {{ product.sku ?? t('inventory.no_sku') }}
                                                </div>
                                            </div>

                                            <div class="product-price mb-3">
                                                {{ formatMoney(getSalePrice(product)) }}
                                            </div>

                                            <div class="product-meta-list mb-3">
                                                <div class="product-meta-row">
                                                    <span>{{ t('inventory.in_warehouse') }}</span>
                                                    <strong>{{ getAvailableQuantity(product) }}</strong>
                                                </div>
                                                <div class="product-meta-row">
                                                    <span>{{ t('inventory.reserved') }}</span>
                                                    <strong>{{ getProductReservedQuantity(product) }}</strong>
                                                </div>
                                            </div>

                                            <button
                                                type="button"
                                                class="btn btn-primary w-100 mt-auto"
                                                :disabled="!canSell || isProductOutOfStock(product)"
                                                @click="addToCart(product)"
                                            >
                                                <i class="icon-base ti tabler-plus me-1"></i>
                                                {{
                                                    isProductOutOfStock(product)
                                                        ? t('inventory.the_product_is_out_of_stock')
                                                        : t('inventory.add_to_cart')
                                                }}
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                <div
                                    v-if="!productsData.length"
                                    class="col-12"
                                >
                                    <div class="empty-products card border-0 shadow-sm">
                                        <div class="card-body text-center py-5">
                                            <div class="empty-icon mb-3">
                                                <i class="icon-base ti tabler-search-off"></i>
                                            </div>
                                            <h6 class="mb-1">{{ t('inventory.product_not_found') }}</h6>
                                            <p class="text-muted mb-0">
                                                {{ t('inventory.try_changing_the_search_or_filter_conditions') }}
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="mt-4" v-if="paginationLinks.length">
                                <Pagination :links="paginationLinks" />
                            </div>
                        </div>

                        <div class="col-lg-4">
                            <div class="cart-sidebar card border-0 shadow-sm">
                                <div class="card-body p-3 p-md-4">
                                    <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
                                        <div>
                                            <h5 class="mb-1">{{ t('inventory.cart') }}</h5>
                                            <p class="text-muted mb-0">
                                                {{ t('inventory.manage_the_order_and_complete_the_sale') }}
                                            </p>
                                        </div>

                                        <button
                                            v-if="cart.length"
                                            type="button"
                                            class="btn btn-sm btn-outline-danger"
                                            @click="clearCart()"
                                        >
                                            <i class="icon-base ti tabler-trash me-1"></i>
                                            {{ t('inventory.clear') }}
                                        </button>
                                    </div>

                                    <div class="person-card mb-3">
                                        <label class="form-label fw-semibold mb-2">
                                            {{ t('inventory.customer_optional') }}
                                        </label>
                                        <select
                                            v-model="selectedPersonId"
                                            class="form-select"
                                        >
                                            <option value="">{{ t('inventory.select_customer_optional') }}</option>
                                            <option
                                                v-for="person in localPeople"
                                                :key="person.id"
                                                :value="person.id"
                                            >
                                                {{ person.name }}{{ person.surname ? ` ${person.surname}` : "" }}
                                            </option>
                                        </select>
                                    </div>

                                    <div class="cart-steps mb-3">
                                        <button
                                            type="button"
                                            class="step-pill"
                                            :class="{ active: step === 'cart' }"
                                            @click="step = 'cart'"
                                        >
                                            <i class="icon-base ti tabler-shopping-cart me-1"></i>
                                            {{ t('inventory.cart') }}
                                        </button>
                                        <button
                                            type="button"
                                            class="step-pill"
                                            :class="{ active: step === 'payment' }"
                                            :disabled="!cart.length"
                                            @click="goToPayment"
                                        >
                                            <i class="icon-base ti tabler-credit-card me-1"></i>
                                            {{ t('people.payment') }}
                                        </button>
                                    </div>

                                    <div v-if="!cart.length" class="empty-cart">
                                        <div class="empty-icon mb-3">
                                            <i class="icon-base ti tabler-shopping-cart-off"></i>
                                        </div>
                                        <h6 class="mb-1">{{ t('inventory.the_cart_is_empty') }}</h6>
                                        <p class="text-muted mb-0">
                                            {{ t('inventory.select_products_from_the_left_section') }}
                                        </p>
                                    </div>

                                    <template v-else>
                                        <div class="cart-items">
                                            <div
                                                v-for="item in cart"
                                                :key="item.productId"
                                                class="cart-item"
                                            >
                                                <div class="cart-item-media">
                                                    <img
                                                        v-if="item.image"
                                                        :src="item.image"
                                                        :alt="item.name"
                                                    />
                                                    <div
                                                        v-else
                                                        class="cart-item-placeholder d-flex align-items-center justify-content-center"
                                                    >
                                                        <i class="icon-base ti tabler-package"></i>
                                                    </div>
                                                </div>

                                                <div class="cart-item-content">
                                                    <div class="d-flex justify-content-between gap-2">
                                                        <div>
                                                            <div class="cart-item-title">
                                                                {{ item.name }}
                                                            </div>
                                                            <div class="cart-item-subtitle">
                                                                {{ item.sku || t('inventory.no_code') }}
                                                            </div>
                                                        </div>

                                                        <button
                                                            type="button"
                                                            class="btn btn-sm btn-icon btn-outline-danger"
                                                            @click="removeFromCart(item.productId)"
                                                        >
                                                            <i class="icon-base ti tabler-trash"></i>
                                                        </button>
                                                    </div>

                                                    <div class="d-flex justify-content-between align-items-end gap-2 mt-2">
                                                        <div>
                                                            <div class="cart-item-price">
                                                                {{ formatMoney(item.price) }}
                                                            </div>
                                                            <small class="text-muted">
                                                                {{ t('inventory.available_unit_count', { count: item.availableQuantity }) }}
                                                            </small>
                                                        </div>

                                                        <div class="qty-box">
                                                            <button
                                                                type="button"
                                                                class="qty-btn"
                                                                @click="decreaseQuantity(item)"
                                                            >
                                                                <i class="icon-base ti tabler-minus"></i>
                                                            </button>

                                                            <input
                                                                v-model.number="item.quantity"
                                                                type="number"
                                                                min="1"
                                                                :max="item.availableQuantity"
                                                                class="qty-input"
                                                                @change="updateQuantity(item)"
                                                                @blur="updateQuantity(item)"
                                                            />

                                                            <button
                                                                type="button"
                                                                class="qty-btn"
                                                                @click="increaseQuantity(item)"
                                                            >
                                                                <i class="icon-base ti tabler-plus"></i>
                                                            </button>
                                                        </div>
                                                    </div>

                                                    <div class="cart-item-total mt-2">
                                                        {{ t('inventory.total_amount', { amount: formatMoney(getCartItemTotal(item)) }) }}
                                                    </div>
                                                    <div v-if="item.isQrType" class="mt-2">
                                                        <div class="small fw-semibold mb-1">{{ t('inventory.scan_qr_for_sale') }}</div>
                                                        <input
                                                            v-for="(_, qrIndex) in item.qr_codes"
                                                            :key="qrIndex"
                                                            v-model="item.qr_codes[qrIndex]"
                                                            :data-sale-qr="`${item.productId}-${qrIndex}`"
                                                            class="form-control form-control-sm mb-1"
                                                            :placeholder="`${t('inventory.qr_code')} ${qrIndex + 1}`"
                                                            autocomplete="off"
                                                            @keydown.enter.prevent="focusNextQr(item, qrIndex)"
                                                            @change="focusNextQr(item, qrIndex)"
                                                        />
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="order-summary mt-3">
                                            <div class="summary-row">
                                                <span>{{ t('inventory.product_quantity') }}</span>
                                                <strong>{{ totalQuantity }}</strong>
                                            </div>
                                            <div class="summary-row">
                                                <span>{{ t('inventory.subtotal_amount') }}</span>
                                                <strong>{{ formatMoney(subtotal) }}</strong>
                                            </div>
                                            <div class="summary-row">
                                                <span>{{ t('sales.discount') }}</span>
                                                <strong>{{ formatMoney(discountAmount) }}</strong>
                                            </div>
                                            <div class="summary-row total-row">
                                                <span>{{ t('inventory.amount_due') }}</span>
                                                <strong>{{ formatMoney(payableTotal) }}</strong>
                                            </div>
                                        </div>

                                        <div v-if="step === 'cart'" class="mt-3">
                                            <button
                                                type="button"
                                                class="btn btn-primary w-100 py-2"
                                                @click="goToPayment"
                                            >
                                                <i class="icon-base ti tabler-arrow-right me-1"></i>
                                                {{ t('inventory.proceed_to_payment') }}
                                            </button>
                                        </div>

                                        <div v-else class="payment-panel mt-3">
                                            <div class="mb-3">
                                                <label class="form-label fw-semibold">
                                                    {{ t('inventory.discount_percentage') }}
                                                </label>
                                                <div class="discount-row">
                                                    <input
                                                        v-model.number="discountPercent"
                                                        type="number"
                                                        class="form-control"
                                                        min="0"
                                                        max="100"
                                                    />
                                                    <button
                                                        type="button"
                                                        class="btn btn-outline-secondary"
                                                        :class="{ active: discountPercent === 5 }"
                                                        @click="setDiscount(5)"
                                                    >
                                                        5%
                                                    </button>
                                                    <button
                                                        type="button"
                                                        class="btn btn-outline-secondary"
                                                        :class="{ active: discountPercent === 10 }"
                                                        @click="setDiscount(10)"
                                                    >
                                                        10%
                                                    </button>
                                                </div>
                                            </div>

                                            <div class="mb-3">
                                                <label class="form-label fw-semibold">
                                                    {{ t('people.payment_method') }}
                                                </label>
                                                <div class="payment-methods">
                                                    <button
                                                        v-for="method in localPaymentMethods"
                                                        :key="method.id"
                                                        type="button"
                                                        class="payment-method-btn"
                                                        :class="{ active: Number(paymentMethodId) === Number(method.id) }"
                                                        @click="paymentMethodId = method.id"
                                                    >
                                                        <i
                                                            class="icon-base ti me-1"
                                                            :class="paymentMethodIcon(method)"
                                                        ></i>
                                                        {{ translatedPaymentMethodName(method) }}
                                                    </button>
                                                </div>
                                            </div>

                                            <div
                                                v-if="requiresCardType"
                                                class="mb-3"
                                            >
                                                <label class="form-label fw-semibold">
                                                    {{ t('sales.card_type') }}
                                                </label>
                                                <select
                                                    v-model="cardTypeId"
                                                    class="form-select"
                                                    required
                                                >
                                                    <option value="" disabled>
                                                        {{ t('sales.select_card_type') }}
                                                    </option>
                                                    <option
                                                        v-for="cardType in availableCardTypes"
                                                        :key="cardType.id"
                                                        :value="cardType.id"
                                                    >
                                                        {{ cardType.name ?? `#${cardType.id}` }}
                                                    </option>
                                                </select>
                                            </div>

                                            <div v-if="isCashPayment" class="mb-3">
                                                <label class="form-label fw-semibold">
                                                    {{ t('inventory.amount_received') }}
                                                </label>
                                                <input
                                                    v-model.number="cashReceived"
                                                    type="number"
                                                    class="form-control"
                                                    min="0"
                                                    :placeholder="t('inventory.enter_the_amount_received')"
                                                />
                                                <div class="change-box mt-2">
                                                    <span>{{ t('inventory.retail') }}</span>
                                                    <strong>{{ formatMoney(changeAmount) }}</strong>
                                                </div>
                                            </div>

                                            <div v-else class="info-box mb-3">
                                                <i class="icon-base ti tabler-info-circle"></i>
                                                <span>{{ t('inventory.for_a_non_cash_payment_you_do_not_need_to_enter_a_cash_amount') }}</span>
                                            </div>

                                            <label class="form-check mb-3">
                                                <input v-model="isHdm" type="checkbox" class="form-check-input" />
                                                <span class="form-check-label">{{ t('sales.fiscal_receipt_3') }}</span>
                                            </label>
                                            <label v-if="isHdm" class="form-check mb-3 ms-3">
                                                <input v-model="hdmProcessedExternally" type="checkbox" class="form-check-input" />
                                                <span class="form-check-label">{{ t('sales.payment_already_fiscalized_externally') }}</span>
                                            </label>

                                            <div class="d-grid gap-2">
                                                <button
                                                    type="button"
                                                    class="btn btn-primary py-2"
                                                    :disabled="!canFinishSale"
                                                    @click="finishSale"
                                                >
                                                    <i class="icon-base ti tabler-check me-1"></i>
                                                    {{ isSubmitting ? t('inventory.saving') : t('inventory.complete_sale') }}
                                                </button>

                                                <button
                                                    type="button"
                                                    class="btn btn-outline-secondary"
                                                    @click="step = 'cart'"
                                                >
                                                    <i class="icon-base ti tabler-arrow-left me-1"></i>
                                                    {{ t('inventory.return_to_cart') }}
                                                </button>
                                            </div>
                                        </div>
                                    </template>

                                    <div v-if="errors" class="alert alert-danger mt-3 mb-0">
                                        {{ errors }}
                                    </div>

                                    <div v-if="success" class="alert alert-success mt-3 mb-0">
                                        {{ success }}
                                    </div>
                                    <div v-if="warning" class="alert alert-warning mt-3 mb-0">
                                        {{ warning }}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>

<style scoped>
.purchase-page {
    padding-bottom: 1.5rem;
}

.purchase-shell {
    background:
        radial-gradient(circle at top right, rgba(115, 103, 240, 0.08), transparent 28%),
        linear-gradient(180deg, #f8fbff 0%, #f6f8fc 100%);
}

.filters-panel,
.cart-sidebar,
.empty-products {
    background: rgba(255, 255, 255, 0.94);
    backdrop-filter: blur(6px);
}

.filter-label {
    color: #5d6679;
    font-size: 0.82rem;
    font-weight: 600;
}

.summary-chip-group {
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
}

.summary-chip {
    display: inline-flex;
    align-items: center;
    gap: 0.45rem;
    padding: 0.55rem 0.9rem;
    border-radius: 999px;
    background: #eef4ff;
    color: #49617f;
    font-size: 0.84rem;
    font-weight: 600;
}

.action-btn {
    min-width: 160px;
}

.product-card {
    border-radius: 1rem;
    overflow: hidden;
    transition:
        transform 0.2s ease,
        box-shadow 0.2s ease,
        border-color 0.2s ease;
}

.product-card:hover {
    transform: translateY(-4px);
    box-shadow: 0 1rem 2rem rgba(67, 89, 113, 0.12) !important;
}

.product-card-disabled {
    opacity: 0.72;
}

.product-card-low {
    box-shadow: 0 0 0 1px rgba(255, 159, 67, 0.25) inset;
}

.product-card-media {
    position: relative;
    height: 220px;
    background: linear-gradient(135deg, #edf3ff 0%, #f8fbff 100%);
}

.product-card-media img,
.cart-item-media img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.product-card-placeholder,
.cart-item-placeholder,
.empty-icon {
    color: #adb5c3;
}

.product-card-placeholder {
    height: 100%;
    font-size: 2.75rem;
}

.product-card-badges {
    position: absolute;
    inset: 1rem 1rem auto;
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
}

.product-title {
    font-size: 1rem;
    font-weight: 700;
    color: #344054;
    line-height: 1.4;
    min-height: 2.8rem;
}

.product-sku,
.cart-item-subtitle {
    color: #8a94a6;
    font-size: 0.82rem;
}

.product-price,
.cart-item-price {
    font-size: 1rem;
    font-weight: 700;
    color: #0d6efd;
}

.product-meta-list {
    display: grid;
    gap: 0.6rem;
}

.product-meta-row,
.summary-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    color: #5d6679;
    font-size: 0.92rem;
}

.empty-products,
.empty-cart {
    border-radius: 1rem;
}

.empty-cart {
    text-align: center;
    padding: 2rem 1rem;
    background: linear-gradient(180deg, #f8fbff 0%, #f2f5fb 100%);
}

.empty-icon {
    font-size: 2.25rem;
}

.cart-sidebar {
    position: sticky;
    top: 88px;
    border-radius: 1rem;
}

.person-card {
    padding: 1rem;
    border-radius: 0.9rem;
    background: #f7f9fc;
}

.cart-steps {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0.75rem;
}

.step-pill,
.payment-method-btn {
    border: 1px solid #d9deea;
    background: #fff;
    color: #5d6679;
    border-radius: 0.9rem;
    min-height: 44px;
    font-weight: 600;
    transition: all 0.2s ease;
}

.step-pill.active,
.payment-method-btn.active {
    background: rgba(13, 110, 253, 0.08);
    border-color: rgba(13, 110, 253, 0.28);
    color: #0d6efd;
}

.step-pill:disabled {
    opacity: 0.65;
    cursor: not-allowed;
}

.cart-items {
    display: grid;
    gap: 0.9rem;
    max-height: 420px;
    overflow-y: auto;
    padding-right: 0.15rem;
}

.cart-item {
    display: grid;
    grid-template-columns: 72px minmax(0, 1fr);
    gap: 0.9rem;
    padding: 0.9rem;
    border-radius: 1rem;
    background: #f9fafc;
}

.cart-item-media {
    width: 72px;
    height: 72px;
    border-radius: 0.9rem;
    overflow: hidden;
    background: linear-gradient(180deg, #eef3fb 0%, #f9fbff 100%);
}

.cart-item-title {
    color: #344054;
    font-weight: 700;
    line-height: 1.4;
}

.qty-box {
    display: inline-flex;
    align-items: center;
    border: 1px solid #d9deea;
    border-radius: 0.9rem;
    overflow: hidden;
    background: #fff;
}

.qty-btn {
    width: 38px;
    height: 38px;
    border: 0;
    background: #fff;
    color: #5d6679;
}

.qty-input {
    width: 64px;
    height: 38px;
    border: 0;
    text-align: center;
    font-weight: 600;
    color: #344054;
}

.qty-input:focus,
.qty-btn:focus {
    outline: none;
}

.cart-item-total,
.total-row {
    font-weight: 700;
    color: #344054;
}

.order-summary,
.change-box,
.info-box {
    padding: 1rem;
    border-radius: 1rem;
    background: #f7f9fc;
}

.order-summary {
    display: grid;
    gap: 0.75rem;
}

.total-row {
    padding-top: 0.75rem;
    border-top: 1px dashed #d9deea;
    font-size: 1rem;
}

.discount-row,
.payment-methods {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto auto;
    gap: 0.75rem;
}

.payment-methods {
    grid-template-columns: repeat(2, minmax(0, 1fr));
}

.change-box,
.info-box {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    color: #5d6679;
}

.info-box {
    justify-content: flex-start;
}

@media (max-width: 991.98px) {
    .cart-sidebar {
        position: static;
    }
}

@media (max-width: 767.98px) {
    .discount-row,
    .payment-methods,
    .cart-steps {
        grid-template-columns: 1fr;
    }

    .cart-item {
        grid-template-columns: 1fr;
    }

    .cart-item-media {
        width: 100%;
        height: 180px;
    }

    .action-btn {
        width: 100%;
    }
}

@media print {
    .filters-panel,
    .btn,
    .cart-steps,
    .person-card,
    .payment-panel,
    .alert {
        display: none !important;
    }

    .col-lg-8 {
        display: none !important;
    }

    .col-lg-4 {
        width: 100% !important;
    }

    .cart-sidebar,
    .purchase-shell {
        box-shadow: none !important;
        background: #fff !important;
    }
}
</style>
