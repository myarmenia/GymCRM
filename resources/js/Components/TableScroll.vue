<script setup>
import { computed, onBeforeUnmount, onMounted, onUpdated, ref, watch } from 'vue';
import { useTrans } from '@/trans';

defineOptions({ inheritAttrs: false });

const top = ref(null);
const body = ref(null);
const viewportWidth = ref(0);
const contentWidth = ref(0);
const hasOverflow = computed(() => viewportWidth.value > 0 && contentWidth.value > viewportWidth.value);
let observer;
let table;

function measure() {
    const scroller = body.value;
    if (!scroller) return;

    const currentTable = scroller.querySelector('table');
    if (observer && currentTable !== table) {
        if (table) observer.unobserve(table);
        if (currentTable) observer.observe(currentTable);
        table = currentTable;
    }

    viewportWidth.value = scroller.clientWidth;
    contentWidth.value = scroller.scrollWidth;
}

function move(target, position) {
    if (target && target.scrollLeft !== position) target.scrollLeft = position;
}

onMounted(() => {
    if (typeof ResizeObserver !== 'undefined') {
        observer = new ResizeObserver(measure);
        observer.observe(body.value);
    } else {
        window.addEventListener('resize', measure);
    }

    measure();
});

onUpdated(measure);

onBeforeUnmount(() => {
    observer?.disconnect();
    window.removeEventListener('resize', measure);
});

watch([viewportWidth, contentWidth], () => {
    if (hasOverflow.value && top.value && body.value) {
        move(top.value, body.value.scrollLeft);
    }
}, { flush: 'post' });
</script>

<template>
    <div class="table-scroll">
        <div
            v-if="hasOverflow"
            ref="top"
            class="table-scroll__top"
            :style="{ width: viewportWidth + 'px' }"
            :aria-label="useTrans('app.table_scroll.horizontal')"
            role="region"
            tabindex="0"
            @scroll.passive="move(body, $event.currentTarget.scrollLeft)"
        >
            <div :style="{ width: contentWidth + 'px' }" class="table-scroll__spacer" aria-hidden="true" />
        </div>
        <div
            ref="body"
            class="table-responsive"
            v-bind="$attrs"
            @scroll.passive="move(top, $event.currentTarget.scrollLeft)"
        >
            <slot />
        </div>
    </div>
</template>

<style scoped>
.table-scroll {
    min-width: 0;
}

.table-scroll__top {
    min-height: 1rem;
    overflow-x: scroll;
    overflow-y: hidden;
}

.table-scroll__spacer {
    height: 1px;
}
</style>

