import type { ComputedRef, InjectionKey, Ref } from 'vue';

/**
 * Fork: on phones the dialogs of the calendar open as a bottom sheet, like in Google Calendar. The calendar
 * provides this context; Modal.vue renders a sheet instead of a centered dialog while `active` is true.
 */
export interface CalendarSheetContext {
    /** The phone layout is shown */
    active: Ref<boolean>;
    /** The open sheet is collapsed to its header, so the calendar (and the time handles) can be used */
    minimized: Ref<boolean>;
    /** Height of the collapsed sheet in px, the calendar keeps that much room free at the bottom */
    peekHeight: Ref<number>;
    /** What a new item would be: shown in the sheet header and updated while the time handles are dragged */
    summary: ComputedRef<{ label: string; time: string } | null>;
}

export const CALENDAR_SHEET_KEY: InjectionKey<CalendarSheetContext | null> =
    Symbol('calendarSheet');
