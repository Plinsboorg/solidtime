import { computed, type ComputedRef, type Ref } from 'vue';
import chroma from 'chroma-js';
import type { Dayjs } from 'dayjs';
import type { Project, Task } from '@/packages/api/src';
import { getDayJsInstance, getLocalizedDayJs } from '../../utils/time';
import type { CalendarSettings } from '../calendarSettings';
import {
    DEFAULT_PLAN_COLOR,
    type PlanCalendar,
    type PlanDayEvent,
    type PlanEvent,
    type PlanItem,
} from './planTypes';

interface Positioned {
    event: PlanEvent;
    startMin: number;
    endMin: number;
    isClippedStart: boolean;
    isClippedEnd: boolean;
    col: number;
}

/** Side-by-side layout for plan items that overlap in time (same approach as the Tracked column). */
function layoutDay(
    events: PlanEvent[],
    dayStart: Dayjs,
    dayEnd: Dayjs,
    visibleStartMin: number,
    visibleEndMin: number,
    timeToMinutesFromMidnight: (time: Dayjs) => number,
    minutesToPixels: (minutes: number) => number
): PlanDayEvent[] {
    const positioned: Positioned[] = events.map((event) => {
        const isClippedStart = event.dayStart.isBefore(dayStart);
        const isClippedEnd = event.dayEnd.isAfter(dayEnd);
        let startMin = isClippedStart ? 0 : timeToMinutesFromMidnight(event.dayStart);
        let endMin = isClippedEnd ? 24 * 60 : timeToMinutesFromMidnight(event.dayEnd);
        startMin = Math.max(startMin, visibleStartMin);
        endMin = Math.min(endMin, visibleEndMin);
        if (endMin <= startMin) {
            endMin = startMin + 1;
        }
        return { event, startMin, endMin, isClippedStart, isClippedEnd, col: 0 };
    });

    positioned.sort((a, b) => {
        if (a.startMin !== b.startMin) return a.startMin - b.startMin;
        return b.endMin - b.startMin - (a.endMin - a.startMin);
    });

    // Greedy column assignment, then groups of transitively overlapping items share a column count
    const result: PlanDayEvent[] = [];
    let group: Positioned[] = [];
    let groupEnd = -1;
    let columnEnds: number[] = [];

    const flush = () => {
        const totalCols = columnEnds.length || 1;
        for (const item of group) {
            result.push({
                event: item.event,
                top: minutesToPixels(item.startMin - visibleStartMin),
                height: Math.max(minutesToPixels(item.endMin - item.startMin), 1),
                left: `${(item.col / totalCols) * 100}%`,
                width: `${(1 / totalCols) * 100}%`,
                isClippedStart: item.isClippedStart,
                isClippedEnd: item.isClippedEnd,
            });
        }
        group = [];
        columnEnds = [];
        groupEnd = -1;
    };

    for (const item of positioned) {
        if (group.length > 0 && item.startMin >= groupEnd) {
            flush();
        }
        let col = columnEnds.findIndex((end) => end <= item.startMin);
        if (col === -1) {
            col = columnEnds.length;
            columnEnds.push(item.endMin);
        } else {
            columnEnds[col] = item.endMin;
        }
        item.col = col;
        group.push(item);
        groupEnd = Math.max(groupEnd, item.endMin);
    }
    if (group.length > 0) {
        flush();
    }

    return result;
}

export function usePlanEvents(params: {
    planItems: () => PlanItem[];
    planCalendars: () => PlanCalendar[];
    projects: () => Project[];
    tasks: () => Task[];
    calendarSettings: Ref<CalendarSettings>;
    viewDays: ComputedRef<Dayjs[]>;
    currentTime: Ref<Dayjs>;
    cssBackground: Ref<string>;
    minutesToPixels: (minutes: number) => number;
    timeToMinutesFromMidnight: (time: Dayjs) => number;
    /** Live values of an item that is being dragged or resized */
    overrides: Ref<Map<string, { start: string; end: string }>>;
}) {
    const calendarsById = computed(() => {
        const map = new Map<string, PlanCalendar>();
        for (const calendar of params.planCalendars()) {
            map.set(calendar.id, calendar);
        }
        return map;
    });

    /** Items of hidden calendars are not shown */
    const visibleItems = computed<PlanItem[]>(() =>
        params.planItems().filter((item) => {
            if (item.calendar_id === null) return true;
            const calendar = calendarsById.value.get(item.calendar_id);
            return calendar === undefined || calendar.is_visible;
        })
    );

    function toEvent(rawItem: PlanItem): PlanEvent {
        const override = params.overrides.value.get(rawItem.id);
        const item = override ? { ...rawItem, ...override } : rawItem;
        const calendar = item.calendar_id ? calendarsById.value.get(item.calendar_id) : undefined;
        const project = params.projects().find((p) => p.id === item.project_id);
        const task = params.tasks().find((t) => t.id === item.task_id);
        const color = calendar?.color ?? DEFAULT_PLAN_COLOR;
        const themeBackground = params.cssBackground.value?.trim() || '#ffffff';
        let backgroundColor = color;
        let borderColor = color;
        try {
            backgroundColor = chroma.mix(color, themeBackground, 0.82, 'lab').hex();
            borderColor = chroma.mix(color, themeBackground, 0.25, 'lab').hex();
        } catch {
            // keep the plain color
        }
        return {
            id: item.id,
            item,
            calendar,
            color,
            backgroundColor,
            borderColor,
            projectName: project?.name,
            projectColor: project?.color,
            taskName: task?.name,
            isLinked: item.time_entry_ids.length > 0,
            isPast: getDayJsInstance()(item.end).isBefore(params.currentTime.value),
            dayStart: getLocalizedDayJs(item.start),
            dayEnd: getLocalizedDayJs(item.end),
        };
    }

    const timedEvents = computed<PlanEvent[]>(() =>
        visibleItems.value.filter((item) => !item.all_day).map(toEvent)
    );

    const eventsByDay = computed(() => {
        const s = params.calendarSettings.value;
        const visibleStartMin = s.startHour * 60;
        const visibleEndMin = s.endHour * 60;
        const result: Record<string, PlanDayEvent[]> = {};
        for (const day of params.viewDays.value) {
            const dayStart = day.startOf('day');
            const dayEnd = day.endOf('day');
            const events = timedEvents.value.filter(
                (ev) => ev.dayStart.isBefore(dayEnd) && ev.dayEnd.isAfter(dayStart)
            );
            result[day.format('YYYY-MM-DD')] = layoutDay(
                events,
                dayStart,
                dayEnd,
                visibleStartMin,
                visibleEndMin,
                params.timeToMinutesFromMidnight,
                params.minutesToPixels
            );
        }
        return result;
    });

    /** All-day items are dates, not points in time: they cover the UTC dates from start (inclusive) to end (exclusive). */
    const allDayByDay = computed(() => {
        const result: Record<string, PlanEvent[]> = {};
        const allDay = visibleItems.value.filter((item) => item.all_day);
        for (const day of params.viewDays.value) {
            const dayStr = day.format('YYYY-MM-DD');
            result[dayStr] = allDay
                .filter(
                    (item) => item.start.slice(0, 10) <= dayStr && item.end.slice(0, 10) > dayStr
                )
                .map(toEvent);
        }
        return result;
    });

    const hasAllDayItems = computed(() =>
        Object.values(allDayByDay.value).some((items) => items.length > 0)
    );

    return {
        calendarsById,
        visibleItems,
        timedEvents,
        eventsByDay,
        allDayByDay,
        hasAllDayItems,
    };
}
