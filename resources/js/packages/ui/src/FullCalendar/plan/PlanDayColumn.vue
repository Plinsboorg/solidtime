<script setup lang="ts">
import {
    ArrowPathIcon,
    BellIcon,
    CheckIcon,
    LinkIcon,
    PlayIcon,
    VideoCameraIcon,
} from '@heroicons/vue/16/solid';
import type { PlanDayEvent, PlanItem } from './planTypes';

defineProps<{
    dayStr: string;
    totalGridHeight: number;
    dayEvents: PlanDayEvent[];
    activeItemId: string | null;
    /** IDs of the plan items that are part of the highlighted plan/tracked connection */
    highlightedIds: Set<string>;
    /** True while any connection is highlighted, the other items step back */
    hasHighlight: boolean;
    showSelection: boolean;
    selectionTop: number;
    selectionHeight: number;
    showNowIndicator: boolean;
    nowIndicatorTop: number;
    formatTime: (iso: string) => string;
}>();

const emit = defineEmits<{
    (e: 'item-pointerdown', event: PointerEvent, item: PlanItem, edge?: 'start' | 'end'): void;
    (e: 'item-click', event: MouseEvent, item: PlanItem): void;
    (e: 'item-open', item: PlanItem): void;
    (e: 'item-track', item: PlanItem): void;
    (e: 'item-hover', item: PlanItem | null): void;
    (e: 'item-pin', item: PlanItem): void;
}>();
</script>

<template>
    <div
        class="fc-plan-col relative border-r border-border/60 pointer-events-none"
        :data-plan-date="dayStr"
        :style="{ height: totalGridHeight + 'px' }">
        <div class="absolute inset-y-0 left-0.5 right-0.5">
            <div
                v-for="dayEvent in dayEvents"
                :key="dayEvent.event.id"
                class="fc-plan-item group pointer-events-auto absolute rounded-sm text-xs cursor-pointer select-none overflow-hidden border border-l-[3px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                :class="{
                    'fc-plan-item-active': activeItemId === dayEvent.event.id,
                    'fc-plan-item-highlight': highlightedIds.has(dayEvent.event.id),
                    'fc-plan-item-dimmed': hasHighlight && !highlightedIds.has(dayEvent.event.id),
                    'fc-plan-item-reminder': dayEvent.event.item.kind === 'reminder',
                    'rounded-t-none': dayEvent.isClippedStart,
                    'rounded-b-none': dayEvent.isClippedEnd,
                }"
                :style="{
                    top: dayEvent.top + 'px',
                    height: dayEvent.height + 'px',
                    left: dayEvent.left,
                    width: dayEvent.width,
                    backgroundColor: dayEvent.event.backgroundColor,
                    borderColor: dayEvent.event.borderColor,
                    zIndex: activeItemId === dayEvent.event.id ? '100' : '1',
                }"
                :data-plan-id="dayEvent.event.id"
                data-testid="plan_item"
                tabindex="0"
                role="button"
                :aria-label="'Plan: ' + dayEvent.event.item.title"
                @pointerdown="emit('item-pointerdown', $event, dayEvent.event.item)"
                @click="emit('item-click', $event, dayEvent.event.item)"
                @keydown.enter.prevent="emit('item-open', dayEvent.event.item)"
                @pointerenter="emit('item-hover', dayEvent.event.item)"
                @pointerleave="emit('item-hover', null)">
                <div
                    v-if="!dayEvent.event.item.is_external && !dayEvent.isClippedStart"
                    class="fc-plan-resizer absolute z-[5] w-full h-2 left-0 top-[-2px] cursor-row-resize"
                    @pointerdown.stop.prevent="
                        emit('item-pointerdown', $event, dayEvent.event.item, 'start')
                    "></div>
                <div class="px-1 py-0.5 h-full overflow-hidden text-2xs leading-tight">
                    <div class="font-semibold flex items-center gap-1">
                        <BellIcon
                            v-if="dayEvent.event.item.kind === 'reminder'"
                            class="w-3 h-3 shrink-0 opacity-70" />
                        <VideoCameraIcon
                            v-else-if="dayEvent.event.item.meeting_url"
                            class="w-3 h-3 shrink-0 opacity-70" />
                        <span class="truncate">{{ dayEvent.event.item.title }}</span>
                        <ArrowPathIcon
                            v-if="dayEvent.event.item.series_id"
                            class="w-2.5 h-2.5 shrink-0 opacity-60"
                            title="Repeats" />
                    </div>
                    <div class="opacity-80 truncate">
                        {{ formatTime(dayEvent.event.item.start) }} –
                        {{ formatTime(dayEvent.event.item.end) }}
                    </div>
                    <div
                        v-if="dayEvent.event.projectName"
                        class="font-medium opacity-90 flex items-center gap-1">
                        <span
                            class="inline-block w-1.5 h-1.5 rounded-full shrink-0"
                            :style="{ backgroundColor: dayEvent.event.projectColor }"></span>
                        <span class="truncate">{{ dayEvent.event.projectName }}</span>
                    </div>
                    <div v-if="dayEvent.event.taskName" class="truncate opacity-90">
                        {{ dayEvent.event.taskName }}
                    </div>
                </div>
                <div class="absolute top-0.5 right-0.5 flex items-center gap-0.5">
                    <button
                        v-if="dayEvent.event.isLinked"
                        type="button"
                        class="fc-plan-badge"
                        data-testid="plan_item_linked"
                        :title="
                            dayEvent.event.item.time_entry_ids.length === 1
                                ? 'Tracked: show the time entry'
                                : 'Tracked: show the ' +
                                  dayEvent.event.item.time_entry_ids.length +
                                  ' time entries'
                        "
                        @pointerdown.stop
                        @click.stop="emit('item-pin', dayEvent.event.item)">
                        <CheckIcon
                            v-if="dayEvent.event.item.time_entry_ids.length > 0"
                            class="w-3 h-3" />
                        <LinkIcon v-else class="w-3 h-3" />
                    </button>
                    <button
                        v-else-if="!dayEvent.event.item.all_day"
                        type="button"
                        class="fc-plan-badge fc-plan-track"
                        data-testid="plan_item_track"
                        title="Track this: create a time entry with this time and category"
                        @pointerdown.stop
                        @click.stop="emit('item-track', dayEvent.event.item)">
                        <PlayIcon class="w-3 h-3" />
                    </button>
                </div>
                <div
                    v-if="!dayEvent.event.item.is_external && !dayEvent.isClippedEnd"
                    class="fc-plan-resizer absolute z-[5] w-full h-2 left-0 bottom-[-2px] cursor-row-resize"
                    @pointerdown.stop.prevent="
                        emit('item-pointerdown', $event, dayEvent.event.item, 'end')
                    "></div>
            </div>
        </div>

        <div
            v-if="showNowIndicator"
            class="absolute left-0 right-0 border-t-2 border-red-500/60 z-50 pointer-events-none"
            :style="{ top: nowIndicatorTop + 'px' }"></div>

        <div
            v-if="showSelection"
            class="absolute inset-x-0 pointer-events-none bg-accent border border-dashed border-primary z-[2]"
            data-testid="plan_selection"
            :style="{ top: selectionTop + 'px', height: selectionHeight + 'px' }"></div>
    </div>
</template>

<style scoped>
.fc-plan-item {
    /* Planned, not done: lighter than a tracked entry */
    color: var(--foreground);
    box-shadow: none;
    transition:
        opacity 0.15s ease,
        box-shadow 0.15s ease;
}
.fc-plan-item:hover {
    box-shadow: var(--theme-shadow-dropdown);
}
.fc-plan-item-reminder {
    border-style: dashed;
    border-left-style: solid;
}
.fc-plan-item-active {
    box-shadow: var(--theme-shadow-dropdown);
    opacity: 0.9;
}
.fc-plan-item-highlight {
    box-shadow:
        0 0 0 2px #3b82f6,
        var(--theme-shadow-dropdown);
    z-index: 30 !important;
}
.fc-plan-item-dimmed {
    opacity: 0.35;
}
.fc-plan-badge {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 16px;
    height: 16px;
    border-radius: 9999px;
    background: color-mix(in srgb, var(--foreground) 14%, transparent);
    color: var(--foreground);
}
.fc-plan-badge:hover {
    background: color-mix(in srgb, var(--foreground) 28%, transparent);
}
/* The track button appears on hover; on touch screens there is no hover, so it is always there */
.fc-plan-track {
    opacity: 0;
}
.fc-plan-item:hover .fc-plan-track,
.fc-plan-item:focus-visible .fc-plan-track {
    opacity: 1;
}
@media (hover: none) {
    .fc-plan-track {
        opacity: 1;
    }
}
</style>
