<script setup lang="ts">
/**
 * Fork: the month view. A grid of whole weeks; each day lists its plan items and time entries as small labels
 * in time order, with the tracked total. Tapping a day opens it in the day view, a horizontal swipe changes
 * the month.
 */
import { computed, ref } from 'vue';
import type { Dayjs } from 'dayjs';
import type { DayEvent } from './calendarTypes';
import type { PlanDayEvent, PlanEvent } from './plan/planTypes';
import { getLocalizedDayJs } from '../utils/time';

const props = defineProps<{
    days: Dayjs[];
    /** The shown month, any day in it */
    month: Dayjs;
    eventsByDay: Record<string, DayEvent[]>;
    planEventsByDay: Record<string, PlanDayEvent[]>;
    planAllDayByDay: Record<string, PlanEvent[]>;
    showTracked: boolean;
    showPlan: boolean;
    dailyTotals: Record<string, number>;
    formatDuration: (seconds: number) => string;
}>();

const emit = defineEmits<{
    'open-day': [day: Dayjs];
    prev: [];
    next: [];
}>();

/** Labels shown per day before "+N more" */
const MAX_LABELS = 4;

interface Label {
    id: string;
    start: number;
    title: string;
    kind: 'plan' | 'tracked';
    background: string;
    border: string;
}

const today = computed(() => getLocalizedDayJs().format('YYYY-MM-DD'));
const weekdays = computed(() => props.days.slice(0, 7).map((d) => d.format('dd')));
const weeks = computed(() => {
    const rows: Dayjs[][] = [];
    for (let i = 0; i < props.days.length; i += 7) {
        rows.push(props.days.slice(i, i + 7));
    }
    return rows;
});

function labelsFor(day: Dayjs): Label[] {
    const key = day.format('YYYY-MM-DD');
    const labels: Label[] = [];
    if (props.showPlan) {
        // All-day items first, filled like in the day view
        for (const a of props.planAllDayByDay[key] ?? []) {
            labels.push({
                id: 'a-' + a.id,
                start: Number.NEGATIVE_INFINITY,
                title: a.item.title,
                kind: 'tracked',
                background: a.backgroundColor,
                border: a.borderColor,
            });
        }
        for (const p of props.planEventsByDay[key] ?? []) {
            labels.push({
                id: 'p-' + p.event.id,
                start: p.event.dayStart.valueOf(),
                title: p.event.item.title || p.event.projectName || 'Plan',
                kind: 'plan',
                background: 'transparent',
                border: p.event.color,
            });
        }
    }
    if (props.showTracked) {
        for (const t of props.eventsByDay[key] ?? []) {
            labels.push({
                id: 't-' + t.event.id,
                start: t.event.dayStart.valueOf(),
                title: t.event.title,
                kind: 'tracked',
                background: t.event.backgroundColor,
                border: t.event.borderColor,
            });
        }
    }
    return labels.sort((a, b) => a.start - b.start);
}

const cells = computed(() =>
    weeks.value.map((week) =>
        week.map((day) => {
            const key = day.format('YYYY-MM-DD');
            const labels = labelsFor(day);
            const seconds = props.showTracked ? props.dailyTotals[key] || 0 : 0;
            return {
                day,
                key,
                inMonth: day.month() === props.month.month(),
                isToday: key === today.value,
                labels: labels.slice(0, MAX_LABELS),
                more: Math.max(0, labels.length - MAX_LABELS),
                total: seconds ? props.formatDuration(seconds) : '',
            };
        })
    )
);

// --- Swipe to change the month -------------------------------------------------------------------
const gridRef = ref<HTMLElement | null>(null);
const offset = ref(0);
const animating = ref(false);
let startX = 0;
let startY = 0;
let tracking = false;
let dragging = false;
let suppressClick = false;

function onPointerDown(e: PointerEvent) {
    if (e.pointerType === 'mouse' || animating.value) return;
    tracking = true;
    dragging = false;
    startX = e.clientX;
    startY = e.clientY;
}

function onPointerMove(e: PointerEvent) {
    if (!tracking) return;
    const dx = e.clientX - startX;
    const dy = e.clientY - startY;
    if (!dragging) {
        if (Math.abs(dx) < 10 && Math.abs(dy) < 10) return;
        if (Math.abs(dy) > Math.abs(dx)) {
            tracking = false;
            return;
        }
        dragging = true;
    }
    offset.value = dx;
}

function onPointerUp() {
    if (!tracking) return;
    tracking = false;
    if (!dragging) return;
    dragging = false;
    suppressClick = true;
    setTimeout(() => (suppressClick = false), 0);
    const width = gridRef.value?.clientWidth ?? 1;
    const direction = offset.value < -width * 0.2 ? 1 : offset.value > width * 0.2 ? -1 : 0;
    animating.value = true;
    offset.value = direction === 0 ? 0 : -direction * width;
    setTimeout(() => {
        if (direction === 1) emit('next');
        if (direction === -1) emit('prev');
        animating.value = false;
        offset.value = 0;
    }, 180);
}

function open(day: Dayjs) {
    if (suppressClick) return;
    emit('open-day', day);
}

const gridStyle = computed(() => ({
    transform: offset.value ? `translateX(${offset.value}px)` : undefined,
    transition: animating.value ? 'transform 180ms ease-out' : undefined,
}));
</script>

<template>
    <div
        class="flex h-full flex-col overflow-hidden bg-default-background text-foreground border-t border-border"
        data-testid="calendar_month_view">
        <div class="grid grid-cols-7 shrink-0 border-b border-border">
            <div
                v-for="(name, i) in weekdays"
                :key="i"
                class="py-1 text-center text-xs font-medium text-muted-foreground">
                {{ name }}
            </div>
        </div>
        <div
            ref="gridRef"
            class="flex min-h-0 flex-1 flex-col select-none"
            style="touch-action: pan-y"
            :style="gridStyle"
            @pointerdown="onPointerDown"
            @pointermove="onPointerMove"
            @pointerup="onPointerUp"
            @pointercancel="onPointerUp">
            <div
                v-for="(week, w) in cells"
                :key="w"
                class="grid min-h-0 flex-1 grid-cols-7 border-b border-border last:border-b-0">
                <button
                    v-for="cell in week"
                    :key="cell.key"
                    type="button"
                    class="flex min-w-0 flex-col items-stretch gap-px overflow-hidden border-r border-border px-0.5 pt-0.5 text-left last:border-r-0 hover:bg-secondary/40"
                    :class="{ 'opacity-50': !cell.inMonth }"
                    :data-testid="'calendar_month_day_' + cell.key"
                    @click="open(cell.day)">
                    <span class="flex items-center justify-between gap-0.5 px-0.5">
                        <span
                            class="flex h-5 min-w-5 items-center justify-center rounded-full text-xs font-medium"
                            :class="
                                cell.isToday
                                    ? 'bg-accent-default text-white px-1'
                                    : 'text-text-primary'
                            ">
                            {{ cell.day.date() }}
                        </span>
                        <span
                            v-if="cell.total"
                            class="truncate text-[0.625rem] text-muted-foreground">
                            {{ cell.total }}
                        </span>
                    </span>
                    <span
                        v-for="label in cell.labels"
                        :key="label.id"
                        class="block truncate rounded-[3px] px-1 text-[0.625rem] leading-[0.9rem] text-text-primary"
                        :class="label.kind === 'plan' ? 'border border-dashed' : 'border-l-[3px]'"
                        :style="{ background: label.background, borderColor: label.border }"
                        data-testid="calendar_month_label">
                        {{ label.title }}
                    </span>
                    <span v-if="cell.more" class="px-1 text-[0.625rem] text-muted-foreground">
                        +{{ cell.more }}
                    </span>
                </button>
            </div>
        </div>
    </div>
</template>
