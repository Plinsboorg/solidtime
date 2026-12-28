import type { Dayjs } from 'dayjs';

/**
 * Types of the Plan column (fork feature).
 * A plan item is something that is supposed to happen (calendar event or reminder).
 * It never counts as tracked time; "Track this" turns it into a linked time entry.
 */
export interface PlanItem {
    id: string;
    title: string;
    description: string | null;
    location: string | null;
    url: string | null;
    meeting_url: string | null;
    /** UTC, ISO 8601. All-day items: midnight UTC of the first day */
    start: string;
    /** UTC, ISO 8601, exclusive. All-day items: midnight UTC after the last day */
    end: string;
    all_day: boolean;
    kind: 'event' | 'reminder';
    reminders: number[];
    calendar_id: string | null;
    is_external: boolean;
    project_id: string | null;
    task_id: string | null;
    tags: string[];
    billable: boolean;
    /** Shared by the occurrences of a recurring item, null for single items */
    series_id: string | null;
    /** RFC 5545 recurrence rule of the series */
    rrule: string | null;
    time_entry_ids: string[];
    organization_id: string;
    user_id: string;
    created_at: string | null;
    updated_at: string | null;
}

export interface PlanCalendar {
    id: string;
    name: string;
    color: string;
    source: 'local' | 'ics';
    is_read_only: boolean;
    has_ics_url: boolean;
    ics_host: string | null;
    is_visible: boolean;
    project_id: string | null;
    task_id: string | null;
    tags: string[];
    billable: boolean;
    last_synced_at: string | null;
    last_sync_status: 'ok' | 'error' | null;
    last_sync_error: string | null;
    created_at: string | null;
    updated_at: string | null;
}

export type PlanItemBody = Partial<
    Pick<
        PlanItem,
        | 'title'
        | 'description'
        | 'location'
        | 'url'
        | 'start'
        | 'end'
        | 'all_day'
        | 'kind'
        | 'reminders'
        | 'calendar_id'
        | 'project_id'
        | 'task_id'
        | 'tags'
        | 'billable'
        | 'rrule'
    >
> & { scope?: PlanScope };

/** Which occurrences of a recurring item a change applies to */
export type PlanScope = 'this' | 'following' | 'all';

export type PlanCalendarBody = Partial<
    Pick<
        PlanCalendar,
        'name' | 'color' | 'is_visible' | 'project_id' | 'task_id' | 'tags' | 'billable'
    >
> & { source?: 'local' | 'ics'; ics_url?: string | null };

export interface PlanTrackBody {
    start?: string;
    end?: string;
    description?: string;
}

export type PlanColumns = 'both' | 'plan' | 'tracked';

export interface PlanSettings {
    columns: PlanColumns;
}

/** A timed plan item prepared for rendering */
export interface PlanEvent {
    id: string;
    item: PlanItem;
    calendar?: PlanCalendar;
    color: string;
    backgroundColor: string;
    borderColor: string;
    projectName?: string;
    projectColor?: string;
    taskName?: string;
    isLinked: boolean;
    isPast: boolean;
    dayStart: Dayjs;
    dayEnd: Dayjs;
}

/** A plan item positioned inside one day column */
export interface PlanDayEvent {
    event: PlanEvent;
    top: number;
    height: number;
    left: string;
    width: string;
    isClippedStart: boolean;
    isClippedEnd: boolean;
}

/** The callbacks the calendar needs to work with plan data. All of them act on the data of the current user only. */
export interface PlanActions {
    createItem: (body: PlanItemBody) => Promise<PlanItem | undefined>;
    updateItem: (id: string, body: PlanItemBody) => Promise<PlanItem | undefined>;
    deleteItem: (id: string, scope?: PlanScope) => Promise<void>;
    trackItem: (id: string, body?: PlanTrackBody) => Promise<void>;
    linkTimeEntry: (planItemId: string, timeEntryId: string) => Promise<void>;
    unlinkTimeEntry: (planItemId: string, timeEntryId: string) => Promise<void>;
    createCalendar: (body: PlanCalendarBody) => Promise<PlanCalendar | undefined>;
    updateCalendar: (id: string, body: PlanCalendarBody) => Promise<PlanCalendar | undefined>;
    deleteCalendar: (id: string) => Promise<void>;
    syncCalendar: (id: string) => Promise<void>;
}

export const DEFAULT_PLAN_COLOR = '#3b82f6';
