<script setup lang="ts">
/**
 * Fork: the calendar toolbar on phones: the month (tap for a date picker), a "Today" button with today's date,
 * a "View" button that names the current view and opens the menu for the view and the columns, and the settings
 * (with the plan calendars). Prev/next is a swipe on the grid.
 */
import { computed, ref } from 'vue';
import type { Dayjs } from 'dayjs';
import { parseDate, type DateValue } from '@internationalized/date';
import { ChevronDownIcon } from '@heroicons/vue/20/solid';
import { Popover, PopoverContent, PopoverTrigger } from '../../popover';
import { Calendar } from '../..';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '../../dropdown-menu';
import CalendarSettingsPopover from '../CalendarSettingsPopover.vue';
import type { CalendarSettings } from '../calendarSettings';
import type { PlanColumns } from '../plan/planTypes';
import { firstDayIndex, getLocalizedDayJs, type WeekStartDay } from '../../utils/time';

const props = defineProps<{
    /** First day of the shown range */
    date: Dayjs;
    activeView: string;
    settings: CalendarSettings;
    /** null without the Plan column */
    columns: PlanColumns | null;
}>();

const emit = defineEmits<{
    today: [];
    'change-view': [view: string];
    'go-to-date': [date: Dayjs];
    'update:columns': [value: PlanColumns];
    'update:settings': [value: CalendarSettings];
}>();

const pickerOpen = ref(false);
const today = computed(() => getLocalizedDayJs());

const monthLabel = computed(() =>
    props.date.year() === today.value.year()
        ? props.date.format('MMMM')
        : props.date.format('MMM YYYY')
);

const calendarDate = computed(() => parseDate(props.date.format('YYYY-MM-DD')));
const weekStartsOn = computed((): WeekStartDay => firstDayIndex.value as WeekStartDay);

function pick(value: DateValue | undefined) {
    if (!value) return;
    const date = props.date
        .set('year', value.year)
        .set('month', value.month - 1)
        .set('date', value.day);
    emit('go-to-date', date);
    pickerOpen.value = false;
}

const views = [
    { value: 'timeGridDay', label: 'Day' },
    { value: 'timeGrid3Day', label: '3 days' },
    { value: 'timeGridWeek', label: 'Week' },
    { value: 'dayGridMonth', label: 'Month' },
];

const viewLabel = computed(() => views.find((v) => v.value === props.activeView)?.label ?? '');

const columnOptions: { value: PlanColumns; label: string }[] = [
    { value: 'both', label: 'Plan and tracked' },
    { value: 'plan', label: 'Plan only' },
    { value: 'tracked', label: 'Tracked only' },
];
</script>

<template>
    <div
        class="flex h-12 shrink-0 items-center gap-1 bg-default-background pl-1.5 pr-0.5"
        data-testid="calendar_mobile_toolbar">
        <Popover v-model:open="pickerOpen">
            <PopoverTrigger as-child>
                <button
                    type="button"
                    class="flex min-w-0 items-center gap-0.5 rounded-md px-1 py-1 text-lg font-medium text-text-primary"
                    data-testid="calendar_mobile_month">
                    <span class="truncate">{{ monthLabel }}</span>
                    <ChevronDownIcon
                        class="h-5 w-5 shrink-0 text-muted-foreground transition-transform"
                        :class="{ 'rotate-180': pickerOpen }" />
                </button>
            </PopoverTrigger>
            <PopoverContent class="w-auto p-0" align="start">
                <Calendar
                    mode="single"
                    :model-value="calendarDate"
                    :week-starts-on="weekStartsOn"
                    @update:model-value="pick" />
            </PopoverContent>
        </Popover>

        <div class="ml-auto flex shrink-0 items-center gap-1">
            <button
                type="button"
                class="flex h-8 items-center gap-1 rounded-full border border-border-secondary px-2.5 text-sm text-text-secondary"
                aria-label="Today"
                data-testid="calendar_mobile_today"
                @click="emit('today')">
                <span>Today</span>
                <span class="font-semibold text-text-primary tabular-nums">{{ today.date() }}</span>
            </button>

            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <button
                        type="button"
                        class="flex h-8 items-center gap-1 rounded-full border border-border-secondary pl-2.5 pr-1.5 text-sm text-text-secondary"
                        aria-label="View"
                        data-testid="calendar_mobile_view_menu">
                        <span>View</span>
                        <span class="font-semibold text-text-primary">{{ viewLabel }}</span>
                        <ChevronDownIcon class="-ml-0.5 h-4 w-4 text-muted-foreground" />
                    </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" class="min-w-48">
                    <DropdownMenuLabel>View</DropdownMenuLabel>
                    <DropdownMenuRadioGroup
                        :model-value="activeView"
                        @update:model-value="(v) => emit('change-view', String(v))">
                        <DropdownMenuRadioItem
                            v-for="view in views"
                            :key="view.value"
                            :value="view.value"
                            :data-testid="'calendar_mobile_view_' + view.value">
                            {{ view.label }}
                        </DropdownMenuRadioItem>
                    </DropdownMenuRadioGroup>
                    <template v-if="columns !== null">
                        <DropdownMenuSeparator />
                        <DropdownMenuLabel>Columns</DropdownMenuLabel>
                        <DropdownMenuRadioGroup
                            :model-value="columns"
                            @update:model-value="(v) => emit('update:columns', v as PlanColumns)">
                            <DropdownMenuRadioItem
                                v-for="option in columnOptions"
                                :key="option.value"
                                :value="option.value"
                                :data-testid="'calendar_mobile_columns_' + option.value">
                                {{ option.label }}
                            </DropdownMenuRadioItem>
                        </DropdownMenuRadioGroup>
                    </template>
                </DropdownMenuContent>
            </DropdownMenu>

            <CalendarSettingsPopover
                class="fc-mobile-settings"
                :settings="settings"
                @update:settings="(v) => emit('update:settings', v)">
                <template v-if="$slots['settings-extra']" #extra>
                    <slot name="settings-extra" />
                </template>
            </CalendarSettingsPopover>
        </div>
    </div>
</template>

<style scoped>
/* The shared settings button is an outlined box on desktop, a plain icon here */
:deep(button[aria-label='Calendar settings']) {
    border: 0;
    box-shadow: none;
    background: transparent;
    height: 2.25rem;
    width: 2.25rem;
    border-radius: 9999px;
    padding: 0;
    justify-content: center;
}
</style>
