<script setup>
import { computed, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { translate } from '/resources/js/trans'

const props = defineProps({
    months: { type: Array, required: true },
    start: { type: String, default: '' },
    end: { type: String, default: '' },
})
const emit = defineEmits(['select', 'close'])
const page = usePage()
const t = key => translate(page.props.translations, `app.${key}`)

const months = computed(() => [...props.months].sort((a, b) => a.value.localeCompare(b.value)))
const activeIndex = ref(Math.max(0, months.value.findIndex(month => month.value === props.start?.slice(0, 7))))
const activeMonth = computed(() => months.value[activeIndex.value])
const draftStart = ref(props.start)
const draftEnd = ref(props.end)

const weekdays = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']

const cells = computed(() => {
    if (!activeMonth.value) return []
    const [year, month] = activeMonth.value.value.split('-').map(Number)
    const offset = (new Date(Date.UTC(year, month - 1, 1)).getUTCDay() + 6) % 7
    const days = new Date(Date.UTC(year, month, 0)).getUTCDate()
    return [
        ...Array(offset).fill(null),
        ...Array.from({ length: days }, (_, index) => ({
            day: index + 1,
            date: `${activeMonth.value.value}-${String(index + 1).padStart(2, '0')}`,
        })),
    ]
})

const selectDay = date => {
    if (!draftStart.value || draftEnd.value) {
        draftStart.value = date
        draftEnd.value = ''
        return
    }

    const [start, end] = [draftStart.value, date].sort()
    draftStart.value = start
    draftEnd.value = end
    emit('select', { start, end })
}

const dayClass = date => {
    if (date === draftStart.value || date === draftEnd.value) return 'btn-primary'
    if (draftStart.value && draftEnd.value && date > draftStart.value && date < draftEnd.value) return 'btn-label-primary'
    return 'btn-outline-secondary border-0'
}
</script>

<template>
    <div class="generated-range-calendar card shadow border" role="dialog" :aria-label="t('operations.select_range')" @keydown.esc.stop="emit('close')">
        <div class="card-body p-3">
            <div class="d-flex align-items-center justify-content-between gap-2 mb-3">
                <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="activeIndex === 0" :aria-label="t('operations.previous_month')" @click="activeIndex--">
                    <i class="ti tabler-chevron-left"></i>
                </button>
                <span class="fw-semibold text-center">{{ activeMonth?.label }}</span>
                <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="activeIndex >= months.length - 1" :aria-label="t('operations.next_month')" @click="activeIndex++">
                    <i class="ti tabler-chevron-right"></i>
                </button>
                <button type="button" class="btn-close" :aria-label="t('operations.close_range_calendar')" @click="emit('close')"></button>
            </div>
            <div class="small text-muted mb-2" aria-live="polite">
                {{ draftStart && !draftEnd ? t('operations.choose_range_end') : t('operations.choose_range_start') }}
            </div>
            <div class="range-days">
                <div v-for="weekday in weekdays" :key="weekday" class="small text-muted text-center" :title="t(`staff_reports.${weekday}`)">
                    {{ t(`staff_reports.${weekday}`).slice(0, 3) }}
                </div>
                <template v-for="(cell, index) in cells" :key="cell?.date ?? `empty-${index}`">
                    <button
                        v-if="cell"
                        type="button"
                        class="btn btn-sm range-day"
                        :class="dayClass(cell.date)"
                        :aria-label="cell.date"
                        :aria-pressed="cell.date === draftStart || cell.date === draftEnd"
                        @click="selectDay(cell.date)"
                    >
                        {{ cell.day }}
                    </button>
                    <span v-else></span>
                </template>
            </div>
            <div v-if="draftStart" class="small mt-3 text-center">
                {{ draftStart }}<template v-if="draftEnd"> – {{ draftEnd }}</template>
            </div>
        </div>
    </div>
</template>

<style scoped>
.generated-range-calendar {
    position: absolute;
    top: calc(100% + .25rem);
    right: 0;
    z-index: 1050;
    width: min(330px, calc(100vw - 2.5rem));
}

.range-days {
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    gap: 3px;
}

.range-day {
    min-width: 0;
    padding: .35rem .15rem;
}
</style>
