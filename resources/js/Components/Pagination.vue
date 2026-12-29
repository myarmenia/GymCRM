<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useTrans } from '@/trans';

const props = defineProps({
    links: { type: Array, default: () => [] },
    paginator: { type: Object, default: null },
    list: { type: String, default: '' },
});

const page = usePage();
const sizes = ['10', '20', '50', '100', 'all'];
const t = (key, values) => useTrans('app.pagination.' + key, values);
const selectedSize = computed(() => props.paginator?.selected_size);
const all = computed(() => selectedSize.value === 'all');
const nextUrl = computed(() => all.value ? props.paginator?.next_page_url : null);
const sentinel = ref(null);
const loading = ref(false);
const changing = ref(false);
const failed = ref(false);
let cancelLoad;
let removeBeforeListener;

function pageUrl(number) {
    const url = new URL(page.url, window.location.origin);
    const key = props.paginator.page_name;
    url.searchParams.delete(key);
    if (number > 1) url.searchParams.set(key, number);
    return url;
}

function linkUrl(href) {
    if (!props.paginator) return href;

    const number = new URL(href, window.location.origin).searchParams.get(props.paginator.page_name);
    return pageUrl(Number(number)).href;
}

function changeSize(event) {
    const select = event.target;
    const url = pageUrl(1);
    url.searchParams.set(props.paginator.size_key, select.value);
    changing.value = true;

    router.get(url, {}, {
        preserveState: true,
        preserveScroll: true,
        onFinish: () => {
            changing.value = false;
            select.value = selectedSize.value;
        },
    });
}

function loadNext() {
    if (loading.value || changing.value || !nextUrl.value) return;

    const number = Number(props.paginator.current_page) + 1;
    const url = pageUrl(number);
    let completed = false;
    let cancelled = false;
    failed.value = false;
    loading.value = true;

    router.get(url, {}, {
        only: [props.list],
        preserveState: true,
        preserveScroll: true,
        preserveUrl: true,
        async: true,
        headers: { 'X-List-Append': props.list },
        onCancelToken: token => { cancelLoad = token.cancel; },
        onCancel: () => { cancelled = true; },
        onSuccess: result => {
            completed = Number(result.props[props.list]?.current_page) === number;
        },
        onFinish: () => {
            loading.value = false;
            cancelLoad = undefined;
            failed.value = !completed && !cancelled;
        },
    });
}

onMounted(() => {
    removeBeforeListener = router.on('before', ({ detail: { visit } }) => {
        if (!visit.headers['X-List-Append']) {
            cancelLoad?.();
            failed.value = false;
        }
    });
});

onBeforeUnmount(() => {
    removeBeforeListener?.();
    cancelLoad?.();
});

watch([sentinel, nextUrl, loading, changing, failed], ([target, url, pending, switching, error], _, onCleanup) => {
    if (!target || !url || pending || switching || error || !window.IntersectionObserver) return;

    const observer = new IntersectionObserver(entries => {
        if (entries.some(entry => entry.isIntersecting)) loadNext();
    }, { rootMargin: '0px 0px 200px 0px' });

    observer.observe(target);
    onCleanup(() => observer.disconnect());
}, { flush: 'post' });
</script>

<template>
    <div class="d-flex justify-content-end mt-4 flex-wrap" :class="paginator ? 'align-items-center gap-2' : 'gap-1'">
        <label v-if="paginator" class="d-flex align-items-center gap-2">
            <span>{{ t('rows_per_page') }}</span>
            <select :value="selectedSize" :disabled="changing" class="form-select form-select-sm w-auto" @change="changeSize">
                <option v-for="size in sizes" :key="size" :value="size">
                    {{ size === 'all' ? t('all') : size }}
                </option>
            </select>
        </label>

        <template v-if="all">
            <span class="text-muted" role="status">
                {{ t('shown', { shown: paginator.data.length, total: paginator.total }) }}
            </span>
            <div v-if="nextUrl" ref="sentinel">
                <button type="button" class="btn btn-sm btn-outline-primary" :disabled="loading || changing" @click="loadNext">
                    {{ loading ? t('loading') : failed ? t('retry') : t('load_more') }}
                </button>
            </div>
        </template>

        <template v-else-if="!paginator || paginator.last_page > 1">
            <template v-for="(link, index) in paginator?.links ?? links" :key="index">
                <Link
                    v-if="link.url"
                    :href="linkUrl(link.url)"
                    preserve-scroll
                    :preserve-state="Boolean(paginator)"
                    :aria-current="link.active ? 'page' : undefined"
                    class="px-4 py-2 border rounded text-sm"
                    :class="link.active ? 'bg-primary text-white border-primary' : 'bg-white text-dark'"
                    v-html="link.label"
                />
                <span
                    v-else
                    class="px-4 py-2 border rounded text-sm text-muted bg-light"
                    v-html="link.label"
                />
            </template>
        </template>
    </div>
</template>
