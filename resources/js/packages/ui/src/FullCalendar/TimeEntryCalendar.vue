<script setup lang="ts">
import {
    ref,
    computed,
    watch,
    inject,
    type ComputedRef,
    nextTick,
    onMounted,
    onActivated,
    onDeactivated,
    onUnmounted,
    provide,
} from 'vue';
import { useEventListener, useLocalStorage, useMediaQuery, useResizeObserver } from '@vueuse/core';
import { useCssVariable } from '../utils/useCssVariable';
import { useBreaksEnabled } from '../utils/useBreaksEnabled';
import { getLocalizedDayJs, getLocalizedDayJsFromMinutes } from '../utils/time';
import { LoadingSpinner, TimeEntryCreateModal, TimeEntryEditModal } from '..';
import BreakCreateModal from '../TimeEntry/BreakCreateModal.vue';
import FullCalendarDayHeader from './FullCalendarDayHeader.vue';
import CalendarToolbar from './CalendarToolbar.vue';
import CalendarDayColumn from './CalendarDayColumn.vue';
import type { CalendarSettings } from './calendarSettings';
import {
    ContextMenu,
    ContextMenuContent,
    ContextMenuItem,
    ContextMenuSeparator,
    ContextMenuTrigger,
} from '..';
import {
    PencilIcon,
    DocumentDuplicateIcon,
    TrashIcon,
    ScissorsIcon,
    PlusIcon,
    StopIcon,
    XMarkIcon,
} from '@heroicons/vue/20/solid';
import { Coffee } from '@lucide/vue';
import type { ActivityPeriod } from './activityTypes';
import { SLOT_HEIGHT, TIME_AXIS_WIDTH, slotHeight, type DayEvent } from './calendarTypes';
import { useCalendarGrid } from './useCalendarGrid';
import { useCalendarNavigation } from './useCalendarNavigation';
import { useCalendarEvents } from './useCalendarEvents';
import { useActivityBoxes } from './useActivityBoxes';
import { useEventDrag } from './useEventDrag';
import { useEventResize } from './useEventResize';
import { useSlotSelection } from './useSlotSelection';
import { useContextMenu } from './useContextMenu';
import type {
    TimeEntry,
    Project,
    Client,
    Task,
    CreateProjectBody,
    CreateClientBody,
    Tag,
    Organization,
} from '@/packages/api/src';
import type { Dayjs } from 'dayjs';
// Fork: the Plan column
import { LinkIcon, LinkSlashIcon, PlayIcon } from '@heroicons/vue/20/solid';
import { formatHumanReadableDuration, formatTime } from '../utils/time';
import PlanDayColumn from './plan/PlanDayColumn.vue';
import PlanItemModal from './plan/PlanItemModal.vue';
import PlanToolbarControls from './plan/PlanToolbarControls.vue';
import PlanCalendarsPanel from './plan/PlanCalendarsPanel.vue';
import MonthGrid from './MonthGrid.vue';
import PlanLinkTimeEntryModal from './plan/PlanLinkTimeEntryModal.vue';
import { usePlanEvents } from './plan/usePlanEvents';
import { usePlanInteractions } from './plan/usePlanInteractions';
import { usePlanLinks } from './plan/usePlanLinks';
// Fork: phone layout
import MobileCalendarToolbar from './mobile/MobileCalendarToolbar.vue';
import { CALENDAR_SHEET_KEY } from './mobile/calendarSheet';
import type {
    PlanActions,
    PlanCalendar,
    PlanColumns,
    PlanItem,
    PlanSettings,
} from './plan/planTypes';

const emit = defineEmits<{
    (e: 'dates-change', payload: { start: Dayjs; end: Dayjs }): void;
    (e: 'refresh'): void;
}>();

const props = defineProps<{
    timeEntries: TimeEntry[];
    projects: Project[];
    tasks: Task[];
    clients: Client[];
    tags: Tag[];
    activityPeriods?: ActivityPeriod[];
    loading?: boolean;

    enableEstimatedTime: boolean;
    currency: string;
    canCreateProject: boolean;
    organizationBillableRate: number | null;
    // Local date (YYYY-MM-DD) to open the calendar on, e.g. from a "Fix in calendar" deep link
    initialDate?: string | null;

    createTimeEntry: (
        entry: Omit<TimeEntry, 'id' | 'organization_id' | 'user_id'>
    ) => Promise<void>;
    updateTimeEntry: (entry: TimeEntry) => Promise<void>;
    deleteTimeEntry: (timeEntryId: string) => Promise<void>;
    createProject: (project: CreateProjectBody) => Promise<Project | undefined>;
    createClient: (client: CreateClientBody) => Promise<Client | undefined>;
    createTag: (name: string) => Promise<Tag | undefined>;

    // Fork: the Plan column. Without planActions the calendar behaves like upstream (tracked time only).
    planItems?: PlanItem[];
    planCalendars?: PlanCalendar[];
    planActions?: PlanActions;
}>();

const newEventStart = ref<Dayjs | null>(null);
const newEventEnd = ref<Dayjs | null>(null);
const showCreateBreakModal = ref(false);
const newBreakStart = ref<Dayjs | null>(null);
const newBreakEnd = ref<Dayjs | null>(null);
const showCreateTimeEntryModal = ref<boolean>(false);
const showEditTimeEntryModal = ref<boolean>(false);
const selectedTimeEntry = ref<TimeEntry | null>(null);
const contextMenuOpen = ref(false);

const rootRef = ref<HTMLElement | null>(null);
const scrollerRef = ref<HTMLElement | null>(null);

const calendarSettings = useLocalStorage<CalendarSettings>(
    'solidtime:calendar-settings',
    {
        snapMinutes: 15,
        startHour: 0,
        endHour: 24,
        slotMinutes: 15,
    },
    { mergeDefaults: true }
);

function onSettingsUpdate(newSettings: CalendarSettings) {
    calendarSettings.value = newSettings;
}

// --- Fork: the Plan column ---------------------------------------------------
const planSettings = useLocalStorage<PlanSettings>(
    'solidtime:plan-settings',
    { columns: 'both' },
    { mergeDefaults: true }
);
const planEnabled = computed(() => props.planActions !== undefined);
const planColumns = computed<PlanColumns>(() =>
    planEnabled.value ? planSettings.value.columns : 'tracked'
);
const showPlan = computed(() => planColumns.value !== 'tracked');
const showTracked = computed(() => planColumns.value !== 'plan');
const dayGridTemplate = computed(() => (showPlan.value && showTracked.value ? '1fr 1fr' : '1fr'));
const gridAreaRef = ref<HTMLElement | null>(null);
const showPlanItemModal = ref(false);
const selectedPlanItem = ref<PlanItem | null>(null);
const newPlanStart = ref<string | undefined>(undefined);
const newPlanEnd = ref<string | undefined>(undefined);
const contextMenuPlanItem = ref<PlanItem | null>(null);
const contextMenuInPlan = ref(false);
const contextMenuPlanTime = ref<{ start: Dayjs; end: Dayjs } | null>(null);
const showLinkModal = ref(false);
const linkModalTimeEntry = ref<TimeEntry | null>(null);

const currentTime = ref(getLocalizedDayJs());
let currentTimeInterval: ReturnType<typeof setInterval> | null = null;

const organization = inject<ComputedRef<Organization>>('organization');
const breaksEnabled = useBreaksEnabled();

const {
    slots,
    totalGridHeight,
    formatSlotLabel,
    minutesToPixels,
    pixelsToMinutesFromMidnight,
    timeToMinutesFromMidnight,
    getDayFromClientX,
    clientYToGridPixels,
} = useCalendarGrid(calendarSettings, organization, scrollerRef, rootRef);

const {
    activeView,
    currentDate,
    viewDays,
    rangeLabel,
    emitDatesChange,
    handlePrev,
    handleNext,
    handleToday,
    handleChangeView,
    goToDate,
} = useCalendarNavigation({
    onDatesChange: (payload) => emit('dates-change', payload),
    scrollToCurrentTime: () => scrollToCurrentTime(),
    // Parse as local midnight in the user's timezone — getLocalizedDayJs would
    // treat the bare date as UTC midnight, landing on the previous local day
    // for negative UTC offsets
    initialDate: props.initialDate ? getLocalizedDayJsFromMinutes(props.initialDate, 0) : null,
});

const cssBackground = useCssVariable('--color-bg-background');

const {
    optimisticOverrides,
    calendarEvents,
    eventsByDay,
    dailyTotals,
    dailyBreakTotals,
    isToday,
    nowIndicatorTop,
} = useCalendarEvents({
    timeEntries: () => props.timeEntries,
    projects: () => props.projects,
    clients: () => props.clients,
    tasks: () => props.tasks,
    calendarSettings,
    viewDays,
    currentTime,
    cssBackground,
    minutesToPixels,
    timeToMinutesFromMidnight,
});

function formatPlanTime(iso: string): string {
    return formatTime(iso, organization?.value?.time_format);
}

function openPlanItem(item: PlanItem) {
    // Always edit the latest version of the item
    selectedPlanItem.value = (props.planItems ?? []).find((i) => i.id === item.id) ?? item;
    newPlanStart.value = undefined;
    newPlanEnd.value = undefined;
    showPlanItemModal.value = true;
}

function openNewPlanItem(start: Dayjs, end: Dayjs) {
    selectedPlanItem.value = null;
    newPlanStart.value = start.toISOString();
    newPlanEnd.value = end.toISOString();
    showPlanItemModal.value = true;
}

const {
    overrides: planOverrides,
    activeItemId: planActiveItemId,
    isSelecting: planIsSelecting,
    selectionDay: planSelectionDay,
    selectionTop: planSelectionTop,
    selectionHeight: planSelectionHeight,
    onItemPointerDown: onPlanItemPointerDown,
    onItemClick: onPlanItemClick,
    onColumnPointerDown: onPlanColumnPointerDown,
    clearSelection: clearPlanSelection,
} = usePlanInteractions({
    calendarSettings,
    viewDays,
    totalGridHeight,
    pixelsToMinutesFromMidnight,
    getDayFromClientX,
    clientYToGridPixels,
    updateItem: async (id, body) => {
        await props.planActions?.updateItem(id, body);
    },
    onClickItem: openPlanItem,
    onCreate: openNewPlanItem,
});

const {
    visibleItems: visiblePlanItems,
    eventsByDay: planEventsByDay,
    allDayByDay: planAllDayByDay,
    hasAllDayItems: planHasAllDayItems,
} = usePlanEvents({
    planItems: () => props.planItems ?? [],
    planCalendars: () => props.planCalendars ?? [],
    projects: () => props.projects,
    tasks: () => props.tasks,
    calendarSettings,
    viewDays,
    currentTime,
    cssBackground,
    minutesToPixels,
    timeToMinutesFromMidnight,
    overrides: planOverrides,
});

const {
    lines: planLinkLines,
    planIdByTimeEntryId,
    linkedTimeEntryIds,
    highlightedPlanIds,
    highlightedTimeEntryIds,
    hasHighlight: planHasHighlight,
    hoverPlanItem,
    hoverTimeEntry,
    togglePin: togglePlanPin,
    clearPin: clearPlanPin,
} = usePlanLinks({
    planItems: () => visiblePlanItems.value,
    containerRef: gridAreaRef,
    enabled: () =>
        showPlan.value &&
        showTracked.value &&
        !showPlanItemModal.value &&
        !showLinkModal.value &&
        !showEditTimeEntryModal.value &&
        !showCreateTimeEntryModal.value,
});

/** The live version of the item in the dialog, so that tracking or linking is reflected right away. */
const planModalItem = computed<PlanItem | null>(() => {
    const selected = selectedPlanItem.value;
    if (!selected) return null;
    return (props.planItems ?? []).find((i) => i.id === selected.id) ?? selected;
});

async function trackPlanItem(item: PlanItem) {
    await props.planActions?.trackItem(item.id);
    emit('refresh');
}

function isInPlanColumn(clientX: number): boolean {
    if (!showPlan.value || !rootRef.value) return false;
    const cols = rootRef.value.querySelectorAll<HTMLElement>('.fc-plan-col');
    for (const col of cols) {
        const rect = col.getBoundingClientRect();
        if (clientX >= rect.left && clientX < rect.right) return true;
    }
    return false;
}

function onGridPointerOver(e: PointerEvent) {
    if (e.pointerType === 'touch') return;
    const el = (e.target as HTMLElement).closest<HTMLElement>('[data-event-id]');
    if (el) {
        hoverTimeEntry(el.getAttribute('data-event-id'));
    }
}

function onGridPointerOut(e: PointerEvent) {
    const el = (e.target as HTMLElement).closest<HTMLElement>('[data-event-id]');
    if (el && !el.contains(e.relatedTarget as Node | null)) {
        hoverTimeEntry(null);
    }
}

const contextMenuLinkedPlanItem = computed<PlanItem | null>(() => {
    const entry = contextMenuTimeEntry.value;
    if (!entry) return null;
    const planId = planIdByTimeEntryId.value.get(entry.id);
    return planId ? ((props.planItems ?? []).find((i) => i.id === planId) ?? null) : null;
});

function onCalendarContextMenu(event: MouseEvent) {
    const target = event.target as HTMLElement;
    const planEl = target.closest<HTMLElement>('[data-plan-id]');
    contextMenuPlanItem.value = null;
    contextMenuInPlan.value = false;
    contextMenuPlanTime.value = null;
    if (planEl) {
        const id = planEl.getAttribute('data-plan-id');
        contextMenuPlanItem.value = (props.planItems ?? []).find((i) => i.id === id) ?? null;
        contextMenuInPlan.value = true;
        return;
    }
    if (!target.closest('[data-event-id]') && isInPlanColumn(event.clientX)) {
        contextMenuInPlan.value = true;
        const day = getDayFromClientX(event.clientX);
        if (day) {
            const snap = calendarSettings.value.snapMinutes;
            const minutes =
                Math.floor(pixelsToMinutesFromMidnight(clientYToGridPixels(event.clientY)) / snap) *
                snap;
            const start = getLocalizedDayJsFromMinutes(day, minutes);
            contextMenuPlanTime.value = { start: start.utc(), end: start.add(1, 'hour').utc() };
        }
        return;
    }
    handleCalendarContextMenu(event);
}

function handleContextLink() {
    if (!contextMenuTimeEntry.value) return;
    linkModalTimeEntry.value = contextMenuTimeEntry.value;
    showLinkModal.value = true;
}

async function handleContextUnlink() {
    const entry = contextMenuTimeEntry.value;
    const planItem = contextMenuLinkedPlanItem.value;
    if (!entry || !planItem) return;
    await props.planActions?.unlinkTimeEntry(planItem.id, entry.id);
}

watch(showPlanItemModal, (value) => {
    if (!value) {
        clearPlanSelection();
        emit('refresh');
    }
});
// ------------------------------------------------------------------------------

// --- Fork: phone layout (Google Calendar style) ------------------------------
// The day fits on one screen, prev/next is a swipe, a tap on the grid creates an item whose time can be dragged,
// and the dialogs open as a bottom sheet (see mobile/).
const isPhone = useMediaQuery('(max-width: 639px)');
const sheetMinimized = ref(false);
const sheetPeekHeight = ref(0);
/** A tap on the grid is rounded down to this, like Google Calendar */
const PHONE_TAP_MINUTES = 30;
/** Below this the hours get too small to hit, the grid scrolls instead */
const PHONE_MIN_HOUR_PX = 18;

const anySheetOpen = computed(
    () =>
        isPhone.value &&
        (showCreateTimeEntryModal.value ||
            showEditTimeEntryModal.value ||
            showCreateBreakModal.value ||
            showPlanItemModal.value ||
            showLinkModal.value)
);

function closeAllSheets() {
    showCreateTimeEntryModal.value = false;
    showEditTimeEntryModal.value = false;
    showCreateBreakModal.value = false;
    showPlanItemModal.value = false;
    showLinkModal.value = false;
}

// Fork: on phones a vertical pinch with two fingers zooms the time axis. 1 = the whole day fits on the screen.
const PHONE_MAX_ZOOM = 8;
const phoneZoomStored = useLocalStorage('solidtime-calendar-phone-zoom', 1);
function clampPhoneZoom(zoom: number): number {
    return Number.isFinite(zoom) ? Math.min(PHONE_MAX_ZOOM, Math.max(1, zoom)) : 1;
}
const phoneZoom = ref(clampPhoneZoom(phoneZoomStored.value));

// Fork: on desktop Ctrl + mouse wheel (and a touchpad pinch, which browsers report as Ctrl + wheel) zooms the time axis
const DESKTOP_MIN_ZOOM = 0.5;
const DESKTOP_MAX_ZOOM = 4;
const desktopZoomStored = useLocalStorage('solidtime-calendar-desktop-zoom', 1);
function clampDesktopZoom(zoom: number): number {
    return Number.isFinite(zoom) ? Math.min(DESKTOP_MAX_ZOOM, Math.max(DESKTOP_MIN_ZOOM, zoom)) : 1;
}
const desktopZoom = ref(clampDesktopZoom(desktopZoomStored.value));

function fitSlotsToScreen() {
    if (!isPhone.value) {
        slotHeight.value = SLOT_HEIGHT * desktopZoom.value;
        return;
    }
    if (!scrollerRef.value) {
        slotHeight.value = SLOT_HEIGHT;
        return;
    }
    const count = slots.value.length;
    const available = scrollerRef.value.clientHeight;
    if (!count || available <= 0) return;
    const s = calendarSettings.value;
    const minSlot = (PHONE_MIN_HOUR_PX * s.slotMinutes) / 60;
    slotHeight.value = Math.max(minSlot, available / count) * phoneZoom.value;
}
useResizeObserver(scrollerRef, fitSlotsToScreen);
watch([isPhone, () => slots.value.length], () => nextTick(fitSlotsToScreen));

interface PhoneDraft {
    kind: 'plan' | 'tracked';
    start: Dayjs;
    end: Dayjs;
}

/** The new item whose sheet is open, drawn with drag handles on the grid */
const phoneDraft = computed<PhoneDraft | null>(() => {
    if (!isPhone.value) return null;
    if (
        showPlanItemModal.value &&
        !selectedPlanItem.value &&
        newPlanStart.value &&
        newPlanEnd.value
    ) {
        return {
            kind: 'plan',
            start: getLocalizedDayJs(newPlanStart.value),
            end: getLocalizedDayJs(newPlanEnd.value),
        };
    }
    if (showCreateTimeEntryModal.value && newEventStart.value && newEventEnd.value) {
        return {
            kind: 'tracked',
            start: getLocalizedDayJs(newEventStart.value.toISOString()),
            end: getLocalizedDayJs(newEventEnd.value.toISOString()),
        };
    }
    return null;
});

function setPhoneDraft(kind: PhoneDraft['kind'], start: Dayjs, end: Dayjs) {
    if (kind === 'plan') {
        newPlanStart.value = start.toISOString();
        newPlanEnd.value = end.toISOString();
    } else {
        newEventStart.value = start.utc();
        newEventEnd.value = end.utc();
    }
}

function draftMinutes(draft: PhoneDraft): { day: string; startMin: number; endMin: number } {
    const day = draft.start.format('YYYY-MM-DD');
    const startMin = timeToMinutesFromMidnight(draft.start);
    const endMin = draft.end.isSame(draft.start, 'day')
        ? timeToMinutesFromMidnight(draft.end)
        : 24 * 60;
    return { day, startMin, endMin };
}

const draftBox = computed(() => {
    const draft = phoneDraft.value;
    if (!draft) return null;
    const { day, startMin, endMin } = draftMinutes(draft);
    const index = viewDays.value.findIndex((d) => d.format('YYYY-MM-DD') === day);
    if (index < 0) return null;
    const count = viewDays.value.length;
    const both = showPlan.value && showTracked.value;
    const sub = both && draft.kind === 'tracked' ? 1 : 0;
    const perDay = both ? 2 : 1;
    const startHourMin = calendarSettings.value.startHour * 60;
    return {
        left: ((index + sub / perDay) / count) * 100,
        width: 100 / count / perDay,
        top: minutesToPixels(startMin - startHourMin),
        height: Math.max(minutesToPixels(endMin - startMin), 8),
        label: `${formatPlanTime(draft.start.toISOString())} – ${formatPlanTime(draft.end.toISOString())}`,
    };
});

function phoneTimeRange(start: string, end: string | null): string {
    const day = getLocalizedDayJs(start);
    const label = isToday(day) ? 'Today' : day.format('ddd, D MMM');
    return `${label} · ${formatPlanTime(start)} – ${end ? formatPlanTime(end) : 'now'}`;
}

const sheetSummary = computed(() => {
    const draft = phoneDraft.value;
    if (!draft) {
        // An existing item: its name and time, so a collapsed sheet still says what is open
        if (showPlanItemModal.value && planModalItem.value) {
            const item = planModalItem.value;
            return {
                label: item.title || 'Plan item',
                time: item.all_day
                    ? getLocalizedDayJs(item.start).format('ddd, D MMM') + ' · all day'
                    : phoneTimeRange(item.start, item.end),
            };
        }
        if (showEditTimeEntryModal.value && selectedTimeEntry.value) {
            const entry = selectedTimeEntry.value;
            return {
                label: entry.description || 'Time entry',
                time: phoneTimeRange(entry.start, entry.end),
            };
        }
        return null;
    }
    const day = isToday(draft.start) ? 'Today' : draft.start.format('ddd, D MMM');
    return {
        label: draft.kind === 'plan' ? 'New plan item' : 'New time entry',
        time: `${day} · ${formatPlanTime(draft.start.toISOString())} – ${formatPlanTime(draft.end.toISOString())}`,
    };
});

provide(CALENDAR_SHEET_KEY, {
    active: isPhone,
    minimized: sheetMinimized,
    peekHeight: sheetPeekHeight,
    summary: sheetSummary,
});

// Dragging the handles of the draft
let draftDrag: {
    mode: 'move' | 'start' | 'end';
    pointerId: number;
    y0: number;
    day: string;
    startMin: number;
    endMin: number;
    kind: PhoneDraft['kind'];
} | null = null;

function onDraftPointerDown(e: PointerEvent, mode: 'move' | 'start' | 'end') {
    const draft = phoneDraft.value;
    if (!draft) return;
    e.preventDefault();
    e.stopPropagation();
    const { day, startMin, endMin } = draftMinutes(draft);
    draftDrag = {
        mode,
        pointerId: e.pointerId,
        y0: e.clientY,
        day,
        startMin,
        endMin,
        kind: draft.kind,
    };
    document.addEventListener('pointermove', onDraftPointerMove);
    document.addEventListener('pointerup', onDraftPointerUp);
    document.addEventListener('pointercancel', onDraftPointerUp);
}

function onDraftPointerMove(e: PointerEvent) {
    if (!draftDrag || e.pointerId !== draftDrag.pointerId) return;
    e.preventDefault();
    const s = calendarSettings.value;
    const snap = s.snapMinutes;
    const delta =
        Math.round((((e.clientY - draftDrag.y0) / slotHeight.value) * s.slotMinutes) / snap) * snap;
    const min = s.startHour * 60;
    const max = s.endHour * 60;
    let start = draftDrag.startMin;
    let end = draftDrag.endMin;
    if (draftDrag.mode === 'start') {
        start = Math.min(Math.max(min, start + delta), end - snap);
    } else if (draftDrag.mode === 'end') {
        end = Math.max(Math.min(max, end + delta), start + snap);
    } else {
        const length = end - start;
        start = Math.min(Math.max(min, start + delta), max - length);
        end = start + length;
    }
    setPhoneDraft(
        draftDrag.kind,
        getLocalizedDayJsFromMinutes(draftDrag.day, start),
        getLocalizedDayJsFromMinutes(draftDrag.day, end)
    );
}

function onDraftPointerUp() {
    draftDrag = null;
    document.removeEventListener('pointermove', onDraftPointerMove);
    document.removeEventListener('pointerup', onDraftPointerUp);
    document.removeEventListener('pointercancel', onDraftPointerUp);
}

// Touch gestures: horizontal swipe = prev/next, tap = open / create
const swipeOffset = ref(0);
const swipeAnimating = ref(false);
const swipeStyle = computed(() =>
    swipeOffset.value === 0 && !swipeAnimating.value
        ? undefined
        : {
              transform: `translateX(${swipeOffset.value}px)`,
              transition: swipeAnimating.value ? 'transform 180ms ease-out' : 'none',
          }
);
let touch: {
    id: number;
    x0: number;
    y0: number;
    t0: number;
    target: HTMLElement;
    mode: 'pending' | 'swipe' | 'none';
} | null = null;

// Fork: a long press on an entry or a plan item picks it up: the press is handed to the desktop drag/resize
// code as if it were a mouse press. Near the top or bottom edge it resizes, elsewhere it moves the item.
const LONG_PRESS_MS = 350;
let longPressTimer: ReturnType<typeof setTimeout> | null = null;
let phoneItemDrag = false;
let liftedEl: HTMLElement | null = null;

function clearLongPress() {
    if (longPressTimer) clearTimeout(longPressTimer);
    longPressTimer = null;
}

function endPhoneItemDrag() {
    phoneItemDrag = false;
    liftedEl?.classList.remove('fc-event-lifted');
    liftedEl = null;
    document.removeEventListener('pointerup', endPhoneItemDrag);
    document.removeEventListener('pointercancel', endPhoneItemDrag);
}

function pressEdge(el: HTMLElement, clientY: number): 'start' | 'end' | null {
    const rect = el.getBoundingClientRect();
    const zone = Math.min(20, rect.height / 4);
    if (clientY - rect.top < zone) return 'start';
    if (rect.bottom - clientY < zone) return 'end';
    return null;
}

function startPhoneLongPress(
    pointerId: number,
    clientX: number,
    clientY: number,
    target: HTMLElement
) {
    longPressTimer = null;
    if (!touch || touch.id !== pointerId || touch.mode !== 'pending') return;
    const planEl = target.closest<HTMLElement>('.fc-scroller [data-plan-id]');
    const eventEl = target.closest<HTMLElement>('[data-event-id]');
    const fake = {
        button: 0,
        pointerId,
        pointerType: 'mouse',
        clientX,
        clientY,
        target,
        preventDefault() {},
        stopPropagation() {},
    } as unknown as PointerEvent;
    let started = false;
    if (planEl) {
        const id = planEl.getAttribute('data-plan-id');
        const item = (props.planItems ?? []).find((p) => p.id === id);
        if (item && !item.is_external && planEnabled.value) {
            onPlanItemPointerDown(fake, item, pressEdge(planEl, clientY) ?? undefined);
            started = true;
        }
        liftedEl = planEl;
    } else if (eventEl) {
        const id = eventEl.getAttribute('data-event-id');
        const day = getDayFromClientX(clientX);
        const dayEvent = day
            ? (eventsByDay.value[day] ?? []).find((d) => d.event.id === id)
            : undefined;
        if (day && dayEvent) {
            let edge = pressEdge(eventEl, clientY);
            if (edge === 'start' && dayEvent.isClippedStart) edge = null;
            if (edge === 'end' && (dayEvent.isClippedEnd || dayEvent.event.isRunning)) edge = null;
            if (edge) {
                onResizerPointerDown(fake, dayEvent.event, dayEvent, edge, day);
                started = true;
            } else if (!dayEvent.event.isRunning) {
                onEventPointerDown(fake, dayEvent.event, dayEvent);
                started = true;
            }
        }
        liftedEl = eventEl;
    }
    if (!started) {
        liftedEl = null;
        return;
    }
    // The press is the drag's now: no tap, no swipe, and the scroller must not scroll (see onScrollerTouchMove)
    touch = null;
    removePhoneListeners();
    phoneItemDrag = true;
    liftedEl?.classList.add('fc-event-lifted');
    navigator.vibrate?.(15);
    document.addEventListener('pointerup', endPhoneItemDrag);
    document.addEventListener('pointercancel', endPhoneItemDrag);
}

/** The phone's long press would open the context menu (and Android's text callout) */
function onPhoneContextMenuCapture(e: Event) {
    if (!isPhone.value) return;
    e.preventDefault();
    e.stopPropagation();
}

function onPhonePointerDownCapture(e: PointerEvent) {
    if (!isPhone.value || e.pointerType !== 'touch') return;
    const target = e.target as HTMLElement;
    if (target.closest('.fc-draft')) return;
    // The desktop handlers (drag to select, drag events) are not used with touch on a phone
    e.stopPropagation();
    if (touch || swipeAnimating.value) return;
    touch = {
        id: e.pointerId,
        x0: e.clientX,
        y0: e.clientY,
        t0: Date.now(),
        target,
        mode: 'pending',
    };
    if (target.closest('[data-event-id]') || target.closest('.fc-scroller [data-plan-id]')) {
        const { pointerId, clientX, clientY } = e;
        longPressTimer = setTimeout(
            () => startPhoneLongPress(pointerId, clientX, clientY, target),
            LONG_PRESS_MS
        );
    }
    document.addEventListener('pointermove', onPhonePointerMove);
    document.addEventListener('pointerup', onPhonePointerUp);
    document.addEventListener('pointercancel', onPhonePointerCancel);
}

function onPhonePointerMove(e: PointerEvent) {
    if (!touch || e.pointerId !== touch.id) return;
    const dx = e.clientX - touch.x0;
    const dy = e.clientY - touch.y0;
    if (touch.mode === 'pending') {
        if (Math.abs(dx) > 10 && Math.abs(dx) > Math.abs(dy)) {
            touch.mode = 'swipe';
        } else if (Math.abs(dy) > 10) {
            touch.mode = 'none';
        }
        if (touch.mode !== 'pending') clearLongPress();
    }
    if (touch.mode === 'swipe') {
        swipeOffset.value = dx;
    }
}

function removePhoneListeners() {
    document.removeEventListener('pointermove', onPhonePointerMove);
    document.removeEventListener('pointerup', onPhonePointerUp);
    document.removeEventListener('pointercancel', onPhonePointerCancel);
}

function wait(ms: number) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

async function animateSwipeBack() {
    swipeAnimating.value = true;
    swipeOffset.value = 0;
    await wait(180);
    swipeAnimating.value = false;
}

async function commitSwipe(direction: 1 | -1) {
    // Fork: on the phone day view the page is the whole row (hours included), not only the columns
    const width =
        (phoneDayView.value ? scrollerRef.value?.clientWidth : gridAreaRef.value?.clientWidth) ??
        window.innerWidth;
    swipeAnimating.value = true;
    swipeOffset.value = -direction * width;
    await wait(180);
    // Fork: on the phone day view the neighbour page is now exactly where the new day goes: switch in place
    if (phoneDayView.value) {
        // Keep the scroll position: the neighbour page was shown at it, a jump would show as a jerk at the end
        keepScrollOnce = true;
        if (direction === 1) handleNext();
        else handlePrev();
        keepScrollOnce = false;
        swipeAnimating.value = false;
        swipeOffset.value = 0;
        return;
    }
    swipeAnimating.value = false;
    if (direction === 1) handleNext();
    else handlePrev();
    swipeOffset.value = direction * width;
    await nextTick();
    await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    swipeAnimating.value = true;
    swipeOffset.value = 0;
    await wait(180);
    swipeAnimating.value = false;
}

function onPhonePointerUp(e: PointerEvent) {
    if (!touch || e.pointerId !== touch.id) return;
    clearLongPress();
    const current = touch;
    touch = null;
    removePhoneListeners();
    const dx = e.clientX - current.x0;
    const elapsed = Date.now() - current.t0;
    if (current.mode === 'swipe') {
        const width = gridAreaRef.value?.clientWidth ?? window.innerWidth;
        if (Math.abs(dx) > width * 0.25 || (Math.abs(dx) > 30 && Math.abs(dx) / elapsed > 0.4)) {
            void commitSwipe(dx < 0 ? 1 : -1);
        } else {
            void animateSwipeBack();
        }
        return;
    }
    if (current.mode === 'pending' && elapsed < 500) {
        onPhoneTap(current.target, e.clientX, e.clientY);
    }
}

function onPhonePointerCancel() {
    clearLongPress();
    const wasSwipe = touch?.mode === 'swipe';
    touch = null;
    removePhoneListeners();
    if (wasSwipe) void animateSwipeBack();
}

// Fork: pinch to zoom the time axis. Only the vertical distance of the fingers counts; the time under the
// fingers stays where it is.
const PINCH_MIN_DISTANCE = 40;
let pinch: { distance0: number; zoom0: number; slotsAtMid: number } | null = null;

function pinchGeometry(e: TouchEvent): { distance: number; midY: number } | null {
    const scroller = scrollerRef.value;
    const a = e.touches[0];
    const b = e.touches[1];
    if (!scroller || !a || !b) return null;
    return {
        distance: Math.max(PINCH_MIN_DISTANCE, Math.abs(a.clientY - b.clientY)),
        midY: (a.clientY + b.clientY) / 2 - scroller.getBoundingClientRect().top,
    };
}

function onScrollerTouchStart(e: TouchEvent) {
    if (!isPhone.value || e.touches.length !== 2 || !scrollerRef.value) return;
    const geometry = pinchGeometry(e);
    if (!geometry) return;
    // A pinch is neither a tap nor a swipe
    if (touch) {
        const wasSwipe = touch.mode === 'swipe';
        touch = null;
        removePhoneListeners();
        if (wasSwipe) void animateSwipeBack();
    }
    pinch = {
        distance0: geometry.distance,
        zoom0: phoneZoom.value,
        slotsAtMid: (scrollerRef.value.scrollTop + geometry.midY) / slotHeight.value,
    };
    e.preventDefault();
}

function onScrollerTouchMove(e: TouchEvent) {
    if (phoneItemDrag) {
        if (e.cancelable) e.preventDefault();
        return;
    }
    if (!pinch || e.touches.length !== 2) return;
    e.preventDefault();
    const geometry = pinchGeometry(e);
    if (!geometry) return;
    const anchor = pinch.slotsAtMid;
    phoneZoom.value = clampPhoneZoom((pinch.zoom0 * geometry.distance) / pinch.distance0);
    fitSlotsToScreen();
    nextTick(() => {
        if (scrollerRef.value) {
            scrollerRef.value.scrollTop = anchor * slotHeight.value - geometry.midY;
        }
    });
}

function onScrollerTouchEnd(e: TouchEvent) {
    if (pinch && e.touches.length < 2) {
        pinch = null;
        phoneZoomStored.value = phoneZoom.value;
    }
}

useEventListener(scrollerRef, 'touchstart', onScrollerTouchStart, { passive: false });
useEventListener(scrollerRef, 'touchmove', onScrollerTouchMove, { passive: false });
useEventListener(scrollerRef, 'touchend', onScrollerTouchEnd);
useEventListener(scrollerRef, 'touchcancel', onScrollerTouchEnd);

// Fork: desktop wheel gestures. Ctrl + wheel zooms the time axis around the pointer; tilting the wheel left or
// right (horizontal wheel) goes to the previous or next period, once per gesture.
const WHEEL_NAVIGATION_THRESHOLD = 40;
const WHEEL_GESTURE_GAP_MS = 300;
let horizontalWheel = { delta: 0, done: false };
let horizontalWheelTimer: ReturnType<typeof setTimeout> | null = null;

function onCalendarWheel(e: WheelEvent) {
    const scroller = scrollerRef.value;
    if (isPhone.value || !scroller) return;
    if (e.ctrlKey) {
        e.preventDefault();
        const pointerY = Math.max(0, e.clientY - scroller.getBoundingClientRect().top);
        const anchor = (scroller.scrollTop + pointerY) / slotHeight.value;
        const step = e.deltaMode === 1 ? 0.05 : 0.002;
        desktopZoom.value = clampDesktopZoom(desktopZoom.value * Math.exp(-e.deltaY * step));
        desktopZoomStored.value = desktopZoom.value;
        fitSlotsToScreen();
        nextTick(() => {
            scroller.scrollTop = anchor * slotHeight.value - pointerY;
        });
        return;
    }
    if (e.deltaX === 0 || Math.abs(e.deltaX) <= Math.abs(e.deltaY)) return;
    e.preventDefault();
    if (horizontalWheelTimer) clearTimeout(horizontalWheelTimer);
    horizontalWheelTimer = setTimeout(() => {
        horizontalWheel = { delta: 0, done: false };
    }, WHEEL_GESTURE_GAP_MS);
    if (horizontalWheel.done) return;
    horizontalWheel.delta += e.deltaX;
    if (Math.abs(horizontalWheel.delta) >= WHEEL_NAVIGATION_THRESHOLD) {
        horizontalWheel.done = true;
        if (horizontalWheel.delta > 0) handleNext();
        else handlePrev();
    }
}

useEventListener(rootRef, 'wheel', onCalendarWheel, { passive: false });

function onPhoneTap(target: HTMLElement, x: number, y: number) {
    // Plan items, their badges and the all-day items open with their own click handlers
    if (target.closest('[data-plan-id]') || target.closest('button')) return;
    const eventEl = target.closest<HTMLElement>('[data-event-id]');
    if (eventEl) {
        const id = eventEl.getAttribute('data-event-id');
        const entry = props.timeEntries.find((t) => t.id === id);
        if (entry) {
            closeAllSheets();
            nextTick(() => {
                selectedTimeEntry.value = entry;
                showEditTimeEntryModal.value = true;
            });
        }
        return;
    }
    if (!target.closest('.fc-scroller')) return;
    const day = getDayFromClientX(x);
    if (!day) return;
    const minutes =
        Math.floor(pixelsToMinutesFromMidnight(clientYToGridPixels(y)) / PHONE_TAP_MINUTES) *
        PHONE_TAP_MINUTES;
    const kind: PhoneDraft['kind'] = isInPlanColumn(x) ? 'plan' : 'tracked';
    const draft = phoneDraft.value;
    if (draft) {
        // Like Google Calendar: a tap elsewhere moves the new item there
        if (draft.kind === kind) {
            const { startMin, endMin } = draftMinutes(draft);
            const max = calendarSettings.value.endHour * 60;
            const start = Math.min(minutes, max - (endMin - startMin));
            setPhoneDraft(
                kind,
                getLocalizedDayJsFromMinutes(day, start),
                getLocalizedDayJsFromMinutes(day, start + (endMin - startMin))
            );
        } else {
            closeAllSheets();
        }
        return;
    }
    if (anySheetOpen.value) {
        closeAllSheets();
        return;
    }
    const start = getLocalizedDayJsFromMinutes(day, minutes);
    const end = start.add(1, 'hour');
    if (kind === 'plan') {
        openNewPlanItem(start.utc(), end.utc());
    } else {
        newEventStart.value = start.utc();
        newEventEnd.value = end.utc();
        showCreateTimeEntryModal.value = true;
    }
}

function phoneTrackedLabel(day: Dayjs): string {
    const seconds = dailyTotals.value[day.format('YYYY-MM-DD')] || 0;
    if (!seconds) return '';
    return (
        'Tracked ' +
        formatHumanReadableDuration(
            seconds,
            organization?.value?.interval_format,
            organization?.value?.number_format
        )
    );
}

/** Short "1h 30m" form: a month cell is narrow */
function formatMonthDuration(seconds: number): string {
    const totalMinutes = Math.round(seconds / 60);
    const h = Math.floor(totalMinutes / 60);
    const m = totalMinutes % 60;
    if (h === 0) return `${m}m`;
    return m === 0 ? `${h}h` : `${h}h ${m}m`;
}

/** Fork: a tap on a day of the month view opens that day */
function openDayFromMonth(day: Dayjs) {
    goToDate(day);
    handleChangeView('timeGridDay');
}

const phoneDayView = computed(() => isPhone.value && activeView.value === 'timeGridDay');
const showAllDayRow = computed(
    () => planHasAllDayItems.value || (phoneDayView.value && peekPlanHasAllDayItems.value)
);

// Fork: the phone day view pages like Google Calendar: while swiping, the whole day (date, hours, columns) moves
// as one page, with the previous and the next day attached to its sides. Their data is already loaded (the
// calendar fetches one period before and after).
const neighbourDays = computed<Dayjs[]>(() => {
    if (!phoneDayView.value) return [];
    const day = viewDays.value[0]!;
    return [day.subtract(1, 'day'), day.add(1, 'day')];
});
const peekDays = computed<Dayjs[]>(() =>
    swipeOffset.value === 0 && !swipeAnimating.value ? [] : neighbourDays.value
);
const emptyIdSet = new Set<string>();
const peekPages = computed(() =>
    peekDays.value.map((day, index) => ({
        day,
        dayStr: day.format('YYYY-MM-DD'),
        side: index === 0 ? -1 : 1,
    }))
);
const { eventsByDay: peekEventsByDay } = useCalendarEvents({
    timeEntries: () => props.timeEntries,
    projects: () => props.projects,
    clients: () => props.clients,
    tasks: () => props.tasks,
    calendarSettings,
    viewDays: peekDays,
    currentTime,
    cssBackground,
    minutesToPixels,
    timeToMinutesFromMidnight,
});
// The plan of the neighbours is computed all the time: the all-day row is kept when a neighbour has one, so
// the header does not change height at the end of a swipe
const {
    eventsByDay: peekPlanEventsByDay,
    allDayByDay: peekPlanAllDayByDay,
    hasAllDayItems: peekPlanHasAllDayItems,
} = usePlanEvents({
    planItems: () => props.planItems ?? [],
    planCalendars: () => props.planCalendars ?? [],
    projects: () => props.projects,
    tasks: () => props.tasks,
    calendarSettings,
    viewDays: neighbourDays,
    currentTime,
    cssBackground,
    minutesToPixels,
    timeToMinutesFromMidnight,
    overrides: planOverrides,
});
// ------------------------------------------------------------------------------

const {
    activityBoxesForDay,
    dayHasActivityStatus,
    getActivityBoxLabel,
    getActivityBoxActivities,
    getActivityPercentage,
    getActivityText,
    getTopActivity,
} = useActivityBoxes({
    activityPeriods: () => props.activityPeriods,
    viewDays,
    calendarSettings,
    minutesToPixels,
});

const { isDragging, dragEventId, dragPreviewsByDay, onEventPointerDown } = useEventDrag({
    calendarSettings,
    viewDays,
    optimisticOverrides,
    updateTimeEntry: (entry) => props.updateTimeEntry(entry),
    emitRefresh: () => emit('refresh'),
    minutesToPixels,
    pixelsToMinutesFromMidnight,
    getDayFromClientX,
    clientYToGridPixels,
    onClickEvent: (ev) => {
        selectedTimeEntry.value = ev.timeEntry;
        showEditTimeEntryModal.value = true;
    },
});

const {
    isResizing,
    resizeEventId,
    resizeCurrentTop,
    resizeCurrentHeight,
    resizeCrossDayPreviewsByDay,
    resizeLiveDurationSeconds,
    getResizeOriginalDayStr,
    onResizerPointerDown,
} = useEventResize({
    calendarSettings,
    viewDays,
    eventsByDay,
    optimisticOverrides,
    updateTimeEntry: (entry) => props.updateTimeEntry(entry),
    emitRefresh: () => emit('refresh'),
    minutesToPixels,
    pixelsToMinutesFromMidnight,
    getDayFromClientX,
    clientYToGridPixels,
});

const {
    isSelecting,
    selectionDay,
    selectionTop,
    selectionHeight,
    selectionEndDay,
    selectionEndTop,
    selectionEndHeight,
    selectionIntermediateDays,
    onSlotPointerDown,
    clearSelection,
} = useSlotSelection({
    calendarSettings,
    viewDays,
    totalGridHeight,
    pixelsToMinutesFromMidnight,
    getDayFromClientX,
    clientYToGridPixels,
    onSelectionComplete: (start, end) => {
        newEventStart.value = start;
        newEventEnd.value = end;
        showCreateTimeEntryModal.value = true;
    },
});

const {
    contextMenuTimeEntry,
    handleCalendarContextMenu,
    handleContextEdit,
    handleContextDuplicate,
    handleContextDelete,
    handleContextSplit,
    handleContextStop,
    handleContextDiscard,
    handleContextCreate,
    handleContextCreateBreak,
} = useContextMenu({
    calendarSettings,
    calendarEvents,
    pixelsToMinutesFromMidnight,
    getDayFromClientX,
    clientYToGridPixels,
    createTimeEntry: (entry) => props.createTimeEntry(entry),
    updateTimeEntry: (entry) => props.updateTimeEntry(entry),
    deleteTimeEntry: (id) => props.deleteTimeEntry(id),
    onEditEvent: (entry) => {
        selectedTimeEntry.value = entry;
        showEditTimeEntryModal.value = true;
    },
    onCreateEvent: (start, end) => {
        newEventStart.value = start;
        newEventEnd.value = end;
        showCreateTimeEntryModal.value = true;
    },
    onCreateBreak: (start, end) => {
        newBreakStart.value = start;
        newBreakEnd.value = end;
        showCreateBreakModal.value = true;
    },
    emitRefresh: () => emit('refresh'),
});

watch(showCreateTimeEntryModal, (value) => {
    if (!value) {
        newEventStart.value = null;
        newEventEnd.value = null;
        clearSelection();
        emit('refresh');
    }
});

watch(showCreateBreakModal, (value) => {
    if (!value) {
        newBreakStart.value = null;
        newBreakEnd.value = null;
        emit('refresh');
    }
});

watch(showEditTimeEntryModal, (value) => {
    if (!value) {
        selectedTimeEntry.value = null;
        emit('refresh');
    }
});

/**
 * Guards slot pointer-down so that clicks which dismiss an open Reka UI
 * layer (context menu, popover, dialog) don't simultaneously start a
 * new time-entry selection on the calendar grid.
 *
 * Because Reka's DismissableLayer registers its document-level
 * `pointerdown` listener *without* capture, it fires AFTER the
 * calendar grid's own handler. That means when this guard runs,
 * `contextMenuOpen` (and modal refs) still reflect the *open* state.
 */
function guardedSlotPointerDown(e: PointerEvent) {
    if (contextMenuOpen.value) return;
    if (showCreateTimeEntryModal.value || showEditTimeEntryModal.value) return;
    if (showPlanItemModal.value || showLinkModal.value) return;
    clearPlanPin();
    if (isInPlanColumn(e.clientX)) {
        onPlanColumnPointerDown(e);
        return;
    }
    onSlotPointerDown(e);
}

/** Fork: set while the phone day pager switches days, so the hours do not jump */
let keepScrollOnce = false;

const scrollToCurrentTime = () => {
    if (keepScrollOnce) return;
    nextTick(() => {
        if (!scrollerRef.value) return;
        const now = getLocalizedDayJs();
        const oneHourBefore = now.subtract(1, 'hour');
        const s = calendarSettings.value;
        const startMin = s.startHour * 60;

        const targetMinutes = now.isSame(oneHourBefore, 'day')
            ? oneHourBefore.hour() * 60 + oneHourBefore.minute()
            : now.hour() * 60 + now.minute();

        const scrollTop = minutesToPixels(Math.max(0, targetMinutes - startMin));
        scrollerRef.value.scrollTop = scrollTop;
    });
};

watch(
    () => props.timeEntries,
    () => {
        if (optimisticOverrides.value.size > 0) {
            optimisticOverrides.value = new Map();
        }
    }
);

watch(
    calendarSettings,
    () => {
        emitDatesChange();
    },
    { deep: true }
);

let hasScrolledOnLoad = false;

watch(
    () => props.loading,
    (loading) => {
        if (!loading && !hasScrolledOnLoad) {
            hasScrolledOnLoad = true;
            scrollToCurrentTime();
        }
    }
);

onMounted(() => {
    // Fork: two columns for seven days do not fit a phone, so small screens start with the day view
    if (typeof window !== 'undefined' && window.innerWidth < 640) {
        activeView.value = 'timeGridDay';
    }
    scrollToCurrentTime();
    emitDatesChange();
    currentTimeInterval = setInterval(() => {
        currentTime.value = getLocalizedDayJs();
    }, 60000);
});

onActivated(() => {
    scrollToCurrentTime();
});

onDeactivated(() => {
    contextMenuOpen.value = false;
});

onUnmounted(() => {
    removePhoneListeners();
    onDraftPointerUp();
    slotHeight.value = SLOT_HEIGHT;
    if (currentTimeInterval) {
        clearInterval(currentTimeInterval);
        currentTimeInterval = null;
    }
});

function getEventStyle(dayEvent: DayEvent, dayStr: string): Record<string, string> {
    const ev = dayEvent.event;
    const isResizeTarget = resizeEventId.value === ev.id;

    let top = dayEvent.top;
    let height = dayEvent.height;
    const left = dayEvent.left;
    const width = dayEvent.width;
    let zIndex = '1';

    if (isResizeTarget) {
        const isOnResizeOriginDay = dayStr === getResizeOriginalDayStr();
        if (isOnResizeOriginDay) {
            top = resizeCurrentTop.value;
            height = resizeCurrentHeight.value;
            zIndex = '100';
        }
    }

    return {
        position: 'absolute',
        top: `${top}px`,
        height: `${height}px`,
        left,
        width,
        backgroundColor: ev.backgroundColor,
        borderColor: ev.borderColor,
        zIndex,
    };
}

function getEventOpacityClass(dayEvent: DayEvent, dayStr: string): string {
    const ev = dayEvent.event;
    const isDragTarget = isDragging.value && dragEventId.value === ev.id;
    const isResizeTarget = resizeEventId.value === ev.id;

    if (isDragTarget) return 'opacity-30';

    if (isResizeTarget) {
        const isOnResizeOriginDay = dayStr === getResizeOriginalDayStr();
        if (!isOnResizeOriginDay) return 'opacity-50';
        return 'opacity-100';
    }

    if (planHasHighlight.value) {
        return highlightedTimeEntryIds.value.has(ev.id)
            ? 'opacity-100 fc-event-link-highlight'
            : 'opacity-30';
    }

    return linkedTimeEntryIds.value.has(ev.id) && showPlan.value
        ? 'opacity-90 hover:opacity-100 fc-event-linked'
        : 'opacity-90 hover:opacity-100';
}

function getEventDurationSeconds(dayEvent: DayEvent, dayStr: string): number {
    const ev = dayEvent.event;
    const isResizeTarget = resizeEventId.value === ev.id;

    if (
        isResizeTarget &&
        dayStr === getResizeOriginalDayStr() &&
        resizeLiveDurationSeconds.value !== null
    ) {
        return resizeLiveDurationSeconds.value;
    }

    return ev.durationMinutes * 60;
}
</script>

<template>
    <div
        class="w-full relative h-full flex-1 flex flex-col overflow-hidden min-h-0"
        :style="
            anySheetOpen && sheetMinimized ? { paddingBottom: sheetPeekHeight + 'px' } : undefined
        ">
        <div v-if="loading" class="flex items-center justify-center h-full">
            <div class="flex flex-col items-center space-y-4">
                <LoadingSpinner class="h-8 w-8" />
                <p class="text-muted-foreground">Loading calendar data...</p>
            </div>
        </div>

        <TimeEntryCreateModal
            v-model:show="showCreateTimeEntryModal"
            :enable-estimated-time="enableEstimatedTime"
            :create-time-entry="createTimeEntry"
            :create-client="createClient"
            :create-project="createProject"
            :create-tag="createTag"
            :currency="currency"
            :can-create-project="canCreateProject"
            :organization-billable-rate="organizationBillableRate"
            :tags="tags as any"
            :projects="projects"
            :tasks="tasks"
            :clients="clients"
            :start="newEventStart ? newEventStart.toISOString() : undefined"
            :end="newEventEnd ? newEventEnd.toISOString() : undefined" />

        <BreakCreateModal
            v-model:show="showCreateBreakModal"
            :create-time-entry="createTimeEntry"
            :start="newBreakStart ? newBreakStart.toISOString() : undefined"
            :end="newBreakEnd ? newBreakEnd.toISOString() : undefined" />

        <TimeEntryEditModal
            v-model:show="showEditTimeEntryModal"
            :time-entry="selectedTimeEntry as any"
            :enable-estimated-time="enableEstimatedTime"
            :update-time-entry="updateTimeEntry"
            :delete-time-entry="deleteTimeEntry"
            :create-client="createClient"
            :create-project="createProject"
            :create-tag="createTag"
            :tags="tags as any"
            :projects="projects"
            :tasks="tasks"
            :clients="clients"
            :currency="currency"
            :can-create-project="canCreateProject"
            :organization-billable-rate="organizationBillableRate" />

        <PlanItemModal
            v-if="planActions"
            v-model:show="showPlanItemModal"
            :item="planModalItem"
            :start="newPlanStart"
            :end="newPlanEnd"
            :calendars="planCalendars ?? []"
            :time-entries="timeEntries"
            :projects="projects"
            :tasks="tasks"
            :clients="clients"
            :tags="tags as any"
            :enable-estimated-time="enableEstimatedTime"
            :currency="currency"
            :can-create-project="canCreateProject"
            :organization-billable-rate="organizationBillableRate"
            :create-item="planActions.createItem"
            :update-item="planActions.updateItem"
            :delete-item="planActions.deleteItem"
            :track-item="planActions.trackItem"
            :link-time-entry="planActions.linkTimeEntry"
            :unlink-time-entry="planActions.unlinkTimeEntry"
            :create-client="createClient"
            :create-project="createProject"
            :create-tag="createTag"
            :format-time="formatPlanTime" />

        <PlanLinkTimeEntryModal
            v-if="planActions"
            v-model:show="showLinkModal"
            :time-entry="linkModalTimeEntry"
            :plan-items="visiblePlanItems"
            :calendars="planCalendars ?? []"
            :link-time-entry="planActions.linkTimeEntry"
            :format-time="formatPlanTime" />

        <template v-if="!loading">
            <MobileCalendarToolbar
                v-if="isPhone"
                :date="activeView === 'dayGridMonth' ? currentDate : viewDays[0]!"
                :active-view="activeView"
                :settings="calendarSettings"
                :columns="planActions ? planSettings.columns : null"
                @today="handleToday"
                @change-view="handleChangeView"
                @go-to-date="goToDate"
                @update:columns="(v) => (planSettings.columns = v)"
                @update:settings="onSettingsUpdate">
                <template v-if="planActions" #settings-extra>
                    <PlanCalendarsPanel
                        :calendars="planCalendars ?? []"
                        :projects="projects"
                        :create-calendar="planActions.createCalendar"
                        :update-calendar="planActions.updateCalendar"
                        :delete-calendar="planActions.deleteCalendar"
                        :sync-calendar="planActions.syncCalendar" />
                </template>
            </MobileCalendarToolbar>
            <CalendarToolbar
                v-else
                :range-label="rangeLabel"
                :active-view="activeView"
                :settings="calendarSettings"
                @prev="handlePrev"
                @next="handleNext"
                @today="handleToday"
                @change-view="handleChangeView"
                @update:settings="onSettingsUpdate">
                <template v-if="planActions" #extra>
                    <PlanToolbarControls
                        :columns="planSettings.columns"
                        :calendars="planCalendars ?? []"
                        :projects="projects"
                        :create-calendar="planActions.createCalendar"
                        :update-calendar="planActions.updateCalendar"
                        :delete-calendar="planActions.deleteCalendar"
                        :sync-calendar="planActions.syncCalendar"
                        @update:columns="(v) => (planSettings.columns = v)" />
                </template>
            </CalendarToolbar>

            <ContextMenu v-model:open="contextMenuOpen">
                <ContextMenuTrigger
                    as="div"
                    class="flex-1 min-h-0"
                    @contextmenu="onCalendarContextMenu">
                    <MonthGrid
                        v-if="activeView === 'dayGridMonth'"
                        :days="viewDays"
                        :month="currentDate"
                        :events-by-day="eventsByDay"
                        :plan-events-by-day="planEventsByDay"
                        :plan-all-day-by-day="planAllDayByDay"
                        :show-plan="showPlan"
                        :show-tracked="showTracked"
                        :daily-totals="dailyTotals"
                        :format-duration="formatMonthDuration"
                        @open-day="openDayFromMonth"
                        @prev="handlePrev"
                        @next="handleNext" />
                    <div
                        v-else
                        ref="rootRef"
                        class="fc h-full flex flex-col bg-default-background text-foreground font-inherit border border-border border-l-transparent overflow-hidden"
                        :class="{ 'fc-phone': isPhone }"
                        @pointerdown.capture="onPhonePointerDownCapture"
                        @contextmenu.capture="onPhoneContextMenuCapture">
                        <div
                            class="fc-header-scroll flex border-b border-border shrink-0 sticky top-0 z-10 bg-default-background">
                            <!-- Fork: on phones the header moves with the day while swiping (Google Calendar style) -->
                            <div class="relative flex flex-1 min-w-0" :style="swipeStyle">
                                <div
                                    class="shrink-0 bg-default-background border-r border-border relative z-10"
                                    :class="{ 'border-r-transparent': isPhone }"
                                    :style="{
                                        width: TIME_AXIS_WIDTH + 'px',
                                        minWidth: TIME_AXIS_WIDTH + 'px',
                                    }">
                                    <!-- Fork: Google Calendar puts the date of the day view here -->
                                    <div
                                        v-if="phoneDayView"
                                        class="flex flex-col items-center pt-1.5 pb-1"
                                        data-testid="calendar_mobile_day_label">
                                        <span
                                            class="text-xs font-medium"
                                            :class="
                                                isToday(viewDays[0]!)
                                                    ? 'text-[#8ab4f8]'
                                                    : 'text-muted-foreground'
                                            "
                                            >{{ viewDays[0]!.format('ddd') }}</span
                                        >
                                        <span
                                            class="mt-0.5 flex h-9 w-9 items-center justify-center rounded-full text-lg font-medium"
                                            :class="
                                                isToday(viewDays[0]!)
                                                    ? 'bg-[#8ab4f8] text-[#062e6f]'
                                                    : 'text-text-primary'
                                            "
                                            >{{ viewDays[0]!.date() }}</span
                                        >
                                    </div>
                                </div>
                                <div
                                    class="grid flex-1 min-w-0"
                                    :style="{
                                        gridTemplateColumns:
                                            'repeat(' + viewDays.length + ', minmax(0, 1fr))',
                                    }">
                                    <div
                                        v-for="day in viewDays"
                                        :key="day.format('YYYY-MM-DD')"
                                        class="fc-col-header-cell min-w-0 border-r border-border bg-default-background text-center"
                                        :class="{
                                            'bg-secondary': isToday(day) && !isPhone,
                                            'fc-day-today': isToday(day),
                                            'px-2 py-3': !isPhone,
                                            'px-1 py-1.5 border-r-transparent': isPhone,
                                        }"
                                        :data-date="day.format('YYYY-MM-DD')">
                                        <!-- Fork: phone header, Google Calendar style -->
                                        <div
                                            v-if="phoneDayView"
                                            class="text-left text-xs text-muted-foreground pt-1"
                                            data-testid="day_duration_summary_phone">
                                            {{ phoneTrackedLabel(day) }}
                                        </div>
                                        <div
                                            v-else-if="isPhone"
                                            class="flex flex-col items-center leading-none">
                                            <span
                                                class="text-[0.6875rem] font-medium"
                                                :class="
                                                    isToday(day)
                                                        ? 'text-[#8ab4f8]'
                                                        : 'text-muted-foreground'
                                                "
                                                >{{ day.format('ddd') }}</span
                                            >
                                            <span
                                                class="mt-0.5 flex h-7 w-7 items-center justify-center rounded-full text-sm font-medium"
                                                :class="
                                                    isToday(day)
                                                        ? 'bg-[#8ab4f8] text-[#062e6f]'
                                                        : 'text-text-primary'
                                                "
                                                >{{ day.date() }}</span
                                            >
                                        </div>
                                        <FullCalendarDayHeader
                                            v-else
                                            :date="day"
                                            :is-today="isToday(day)"
                                            :total-seconds="
                                                dailyTotals[day.format('YYYY-MM-DD')] || 0
                                            "
                                            :break-seconds="
                                                dailyBreakTotals[day.format('YYYY-MM-DD')] || 0
                                            " />
                                        <div
                                            v-if="showPlan && showTracked"
                                            class="grid-cols-2 text-[0.625rem] uppercase tracking-wide text-muted-foreground mt-1 -mb-2"
                                            :class="[
                                                activeView === 'timeGridDay'
                                                    ? 'grid'
                                                    : 'hidden sm:grid',
                                                isPhone ? 'mt-1 mb-0' : '',
                                            ]"
                                            data-testid="plan_column_labels">
                                            <span>Plan</span>
                                            <span>Tracked</span>
                                        </div>
                                        <div
                                            v-if="showPlan && showAllDayRow"
                                            class="mt-2 -mb-1 space-y-0.5 text-left min-h-[1.25rem]"
                                            data-testid="plan_all_day_row">
                                            <button
                                                v-for="allDayEvent in planAllDayByDay[
                                                    day.format('YYYY-MM-DD')
                                                ] || []"
                                                :key="allDayEvent.id"
                                                type="button"
                                                class="block w-full truncate rounded-sm border-l-[3px] px-1 text-left text-2xs leading-5 text-foreground"
                                                :style="{
                                                    backgroundColor: allDayEvent.backgroundColor,
                                                    borderColor: allDayEvent.borderColor,
                                                }"
                                                :title="allDayEvent.item.title"
                                                :data-plan-id="allDayEvent.id"
                                                data-testid="plan_all_day_item"
                                                @click="openPlanItem(allDayEvent.item)">
                                                {{ allDayEvent.item.title }}
                                            </button>
                                        </div>
                                    </div>
                                </div>
                                <!-- Fork: headers of the previous and the next day, attached while swiping -->
                                <div
                                    v-for="page in peekPages"
                                    :key="'peek-header-' + page.dayStr"
                                    class="absolute inset-y-0 w-full flex bg-default-background pointer-events-none border-border"
                                    :class="page.side < 0 ? 'border-r' : 'border-l'"
                                    :style="{ left: page.side * 100 + '%' }"
                                    data-testid="calendar_peek_header">
                                    <div
                                        class="shrink-0 flex flex-col items-center pt-1.5 pb-1"
                                        :style="{
                                            width: TIME_AXIS_WIDTH + 'px',
                                            minWidth: TIME_AXIS_WIDTH + 'px',
                                        }">
                                        <span
                                            class="text-xs font-medium"
                                            :class="
                                                isToday(page.day)
                                                    ? 'text-[#8ab4f8]'
                                                    : 'text-muted-foreground'
                                            "
                                            >{{ page.day.format('ddd') }}</span
                                        >
                                        <span
                                            class="mt-0.5 flex h-9 w-9 items-center justify-center rounded-full text-lg font-medium"
                                            :class="
                                                isToday(page.day)
                                                    ? 'bg-[#8ab4f8] text-[#062e6f]'
                                                    : 'text-text-primary'
                                            "
                                            >{{ page.day.date() }}</span
                                        >
                                    </div>
                                    <div class="flex-1 min-w-0 px-1 py-1.5">
                                        <div class="text-left text-xs text-muted-foreground pt-1">
                                            {{ phoneTrackedLabel(page.day) }}
                                        </div>
                                        <div
                                            v-if="showPlan && showTracked"
                                            class="grid grid-cols-2 text-center text-[0.625rem] uppercase tracking-wide text-muted-foreground mt-1">
                                            <span>Plan</span>
                                            <span>Tracked</span>
                                        </div>
                                        <div
                                            v-if="showPlan && showAllDayRow"
                                            class="mt-2 -mb-1 space-y-0.5 text-left min-h-[1.25rem]">
                                            <div
                                                v-for="allDayEvent in peekPlanAllDayByDay[
                                                    page.dayStr
                                                ] || []"
                                                :key="allDayEvent.id"
                                                class="block w-full truncate rounded-sm border-l-[3px] px-1 text-left text-2xs leading-5 text-foreground"
                                                :style="{
                                                    backgroundColor: allDayEvent.backgroundColor,
                                                    borderColor: allDayEvent.borderColor,
                                                }">
                                                {{ allDayEvent.item.title }}
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div ref="scrollerRef" class="fc-scroller">
                            <!-- Fork: on phones the hours and the columns move with the day while swiping -->
                            <div class="relative flex min-w-0" :style="swipeStyle">
                                <!-- Fork: the previous and the next day, attached while swiping. Read-only. -->
                                <div
                                    v-for="page in peekPages"
                                    :key="'peek-body-' + page.dayStr"
                                    class="absolute top-0 w-full flex bg-default-background pointer-events-none border-border"
                                    :class="page.side < 0 ? 'border-r' : 'border-l'"
                                    :style="{
                                        left: page.side * 100 + '%',
                                        height: totalGridHeight + 'px',
                                    }"
                                    data-testid="calendar_peek_body">
                                    <div
                                        class="shrink-0 relative"
                                        :style="{
                                            width: TIME_AXIS_WIDTH + 'px',
                                            minWidth: TIME_AXIS_WIDTH + 'px',
                                        }">
                                        <div
                                            v-for="(slot, slotIndex) in slots"
                                            :key="slot.time"
                                            class="relative"
                                            :style="{ height: slotHeight + 'px' }">
                                            <span
                                                v-if="slot.isHour && slotIndex > 0"
                                                class="absolute right-2 top-0 -translate-y-1/2 text-xs text-muted-foreground leading-none"
                                                >{{ formatSlotLabel(slot.minutes / 60) }}</span
                                            >
                                        </div>
                                    </div>
                                    <div class="flex-1 min-w-0 relative">
                                        <div
                                            v-for="slot in slots"
                                            :key="'peek-lane-' + slot.time"
                                            class="border-t border-border box-border"
                                            :class="{ 'border-t-transparent': !slot.isHour }"
                                            :style="{ height: slotHeight + 'px' }"></div>
                                        <div
                                            class="absolute inset-0 grid min-w-0"
                                            :style="{ gridTemplateColumns: dayGridTemplate }">
                                            <PlanDayColumn
                                                v-if="showPlan"
                                                :day-str="page.dayStr"
                                                :total-grid-height="totalGridHeight"
                                                :day-events="peekPlanEventsByDay[page.dayStr] || []"
                                                :active-item-id="null"
                                                :highlighted-ids="emptyIdSet"
                                                :has-highlight="false"
                                                :show-selection="false"
                                                :selection-top="0"
                                                :selection-height="0"
                                                :show-now-indicator="
                                                    !showTracked &&
                                                    isToday(page.day) &&
                                                    nowIndicatorTop >= 0
                                                "
                                                :now-indicator-top="nowIndicatorTop"
                                                :format-time="formatPlanTime" />
                                            <CalendarDayColumn
                                                v-if="showTracked"
                                                :day-str="page.dayStr"
                                                :total-grid-height="totalGridHeight"
                                                :has-activity-status="false"
                                                :day-events="peekEventsByDay[page.dayStr] || []"
                                                :get-event-style="getEventStyle"
                                                :get-event-opacity-class="getEventOpacityClass"
                                                :get-event-duration-seconds="
                                                    getEventDurationSeconds
                                                "
                                                :is-dragging="false"
                                                :drag-event-id="null"
                                                :drag-preview="undefined"
                                                :resize-event-id="null"
                                                :resize-cross-day-preview="undefined"
                                                :show-now-indicator="
                                                    isToday(page.day) && nowIndicatorTop >= 0
                                                "
                                                :now-indicator-top="nowIndicatorTop"
                                                :activity-boxes="[]"
                                                :get-activity-box-label="getActivityBoxLabel"
                                                :get-activity-box-activities="
                                                    getActivityBoxActivities
                                                "
                                                :get-activity-percentage="getActivityPercentage"
                                                :get-activity-text="getActivityText"
                                                :get-top-activity="getTopActivity"
                                                :is-day-view="true"
                                                :show-selection="false"
                                                :is-selection-start="false"
                                                :is-selection-intermediate="false"
                                                :is-selection-end="false"
                                                :selection-top="0"
                                                :selection-height="0"
                                                :selection-end-top="0"
                                                :selection-end-height="0" />
                                        </div>
                                    </div>
                                </div>
                                <div
                                    class="shrink-0 bg-default-background border-r border-border relative z-10"
                                    :class="{ 'border-r-transparent': isPhone }"
                                    :style="{
                                        width: TIME_AXIS_WIDTH + 'px',
                                        minWidth: TIME_AXIS_WIDTH + 'px',
                                    }">
                                    <div
                                        v-for="(slot, slotIndex) in slots"
                                        :key="slot.time"
                                        class="fc-timegrid-slot fc-timegrid-slot-label relative text-right border-t box-border"
                                        :class="{
                                            'fc-timegrid-slot-minor border-t-transparent':
                                                !slot.isHour,
                                            'border-border pr-1.5 pt-2': !isPhone,
                                            'border-t-transparent pr-2': isPhone,
                                        }"
                                        :data-time="slot.time"
                                        :style="{ height: slotHeight + 'px' }">
                                        <span
                                            v-if="slot.isHour && (!isPhone || slotIndex > 0)"
                                            class="fc-timegrid-slot-label-cushion text-muted-foreground leading-none block"
                                            :class="
                                                isPhone
                                                    ? 'absolute right-2 top-0 -translate-y-1/2 text-xs'
                                                    : 'text-[0.8125rem] font-light'
                                            ">
                                            {{ formatSlotLabel(slot.minutes / 60) }}
                                        </span>
                                    </div>
                                </div>

                                <div
                                    ref="gridAreaRef"
                                    class="flex-1 min-w-0 relative isolate"
                                    @pointerdown="guardedSlotPointerDown($event)"
                                    @pointerover="onGridPointerOver"
                                    @pointerout="onGridPointerOut">
                                    <div
                                        class="bg-default-background relative"
                                        :style="{ height: totalGridHeight + 'px' }">
                                        <div
                                            class="absolute inset-0 grid"
                                            :style="{
                                                gridTemplateColumns:
                                                    'repeat(' + viewDays.length + ', 1fr)',
                                            }">
                                            <div
                                                v-for="day in viewDays"
                                                :key="'bg-' + day.format('YYYY-MM-DD')"
                                                :style="
                                                    isToday(day)
                                                        ? {
                                                              backgroundColor:
                                                                  'var(--theme-color-default-background)',
                                                          }
                                                        : undefined
                                                " />
                                        </div>
                                        <div
                                            v-for="slot in slots"
                                            :key="'lane-' + slot.time"
                                            class="fc-timegrid-slot fc-timegrid-slot-lane border-t border-border box-border relative"
                                            :class="{
                                                'fc-timegrid-slot-minor border-dotted':
                                                    !slot.isHour && !isPhone,
                                                'border-t-transparent': !slot.isHour && isPhone,
                                            }"
                                            :data-time="slot.time"
                                            :style="{ height: slotHeight + 'px' }"></div>
                                    </div>
                                    <div
                                        class="grid absolute inset-0 pointer-events-none min-w-0"
                                        :style="{
                                            gridTemplateColumns:
                                                'repeat(' + viewDays.length + ', 1fr)',
                                        }">
                                        <div
                                            v-for="day in viewDays"
                                            :key="day.format('YYYY-MM-DD')"
                                            class="fc-day-bounds grid min-w-0 pointer-events-none"
                                            :data-date="day.format('YYYY-MM-DD')"
                                            :style="{ gridTemplateColumns: dayGridTemplate }">
                                            <PlanDayColumn
                                                v-if="showPlan"
                                                :day-str="day.format('YYYY-MM-DD')"
                                                :total-grid-height="totalGridHeight"
                                                :day-events="
                                                    planEventsByDay[day.format('YYYY-MM-DD')] || []
                                                "
                                                :active-item-id="planActiveItemId"
                                                :highlighted-ids="highlightedPlanIds"
                                                :has-highlight="planHasHighlight"
                                                :show-selection="
                                                    (planIsSelecting ||
                                                        (showPlanItemModal &&
                                                            !selectedPlanItem &&
                                                            !isPhone)) &&
                                                    planSelectionDay === day.format('YYYY-MM-DD')
                                                "
                                                :selection-top="planSelectionTop"
                                                :selection-height="planSelectionHeight"
                                                :show-now-indicator="
                                                    !showTracked &&
                                                    isToday(day) &&
                                                    nowIndicatorTop >= 0
                                                "
                                                :now-indicator-top="nowIndicatorTop"
                                                :format-time="formatPlanTime"
                                                @item-pointerdown="onPlanItemPointerDown"
                                                @item-click="onPlanItemClick"
                                                @item-open="openPlanItem"
                                                @item-track="trackPlanItem"
                                                @item-hover="hoverPlanItem"
                                                @item-pin="togglePlanPin" />
                                            <CalendarDayColumn
                                                v-show="showTracked"
                                                :day-str="day.format('YYYY-MM-DD')"
                                                :total-grid-height="totalGridHeight"
                                                :has-activity-status="
                                                    dayHasActivityStatus(day.format('YYYY-MM-DD'))
                                                "
                                                :day-events="
                                                    eventsByDay[day.format('YYYY-MM-DD')] || []
                                                "
                                                :get-event-style="getEventStyle"
                                                :get-event-opacity-class="getEventOpacityClass"
                                                :get-event-duration-seconds="
                                                    getEventDurationSeconds
                                                "
                                                :is-dragging="isDragging"
                                                :drag-event-id="dragEventId"
                                                :drag-preview="
                                                    dragPreviewsByDay[day.format('YYYY-MM-DD')]
                                                "
                                                :resize-event-id="resizeEventId"
                                                :resize-cross-day-preview="
                                                    isResizing
                                                        ? resizeCrossDayPreviewsByDay[
                                                              day.format('YYYY-MM-DD')
                                                          ]
                                                        : undefined
                                                "
                                                :show-now-indicator="
                                                    isToday(day) && nowIndicatorTop >= 0
                                                "
                                                :now-indicator-top="nowIndicatorTop"
                                                :activity-boxes="
                                                    activityBoxesForDay(day.format('YYYY-MM-DD'))
                                                "
                                                :get-activity-box-label="getActivityBoxLabel"
                                                :get-activity-box-activities="
                                                    getActivityBoxActivities
                                                "
                                                :get-activity-percentage="getActivityPercentage"
                                                :get-activity-text="getActivityText"
                                                :get-top-activity="getTopActivity"
                                                :is-day-view="activeView === 'timeGridDay'"
                                                :show-selection="
                                                    isSelecting ||
                                                    (showCreateTimeEntryModal && !isPhone)
                                                "
                                                :is-selection-start="
                                                    selectionDay === day.format('YYYY-MM-DD')
                                                "
                                                :is-selection-intermediate="
                                                    selectionIntermediateDays.has(
                                                        day.format('YYYY-MM-DD')
                                                    )
                                                "
                                                :is-selection-end="
                                                    selectionEndDay === day.format('YYYY-MM-DD')
                                                "
                                                :selection-top="selectionTop"
                                                :selection-height="selectionHeight"
                                                :selection-end-top="selectionEndTop"
                                                :selection-end-height="selectionEndHeight"
                                                @activity-pointerdown="guardedSlotPointerDown"
                                                @event-pointerdown="
                                                    (e, dayEvent) =>
                                                        onEventPointerDown(
                                                            e,
                                                            dayEvent.event,
                                                            dayEvent
                                                        )
                                                "
                                                @event-keydown-enter="
                                                    (dayEvent) => {
                                                        selectedTimeEntry =
                                                            dayEvent.event.timeEntry;
                                                        showEditTimeEntryModal = true;
                                                    }
                                                "
                                                @resizer-pointerdown="
                                                    (e, dayEvent, edge) =>
                                                        onResizerPointerDown(
                                                            e,
                                                            dayEvent.event,
                                                            dayEvent,
                                                            edge,
                                                            day.format('YYYY-MM-DD')
                                                        )
                                                " />
                                        </div>
                                    </div>
                                    <!-- Fork: the new item on a phone, with Google Calendar style drag handles -->
                                    <div
                                        v-if="draftBox"
                                        class="fc-draft absolute z-[40] pointer-events-none"
                                        :style="{
                                            top: draftBox.top + 'px',
                                            height: draftBox.height + 'px',
                                            left: draftBox.left + '%',
                                            width: draftBox.width + '%',
                                        }"
                                        data-testid="calendar_draft">
                                        <div
                                            class="absolute inset-x-0.5 inset-y-0 rounded-md border-2 border-[#8ab4f8] bg-[#8ab4f8]/20 pointer-events-auto touch-none overflow-hidden"
                                            data-testid="calendar_draft_body"
                                            @pointerdown="onDraftPointerDown($event, 'move')">
                                            <span
                                                class="block truncate px-1 text-[0.625rem] leading-4 text-text-primary tabular-nums"
                                                >{{ draftBox.label }}</span
                                            >
                                        </div>
                                        <div
                                            class="fc-draft-handle absolute -top-4 left-0 h-8 w-10 pointer-events-auto touch-none flex items-center justify-center"
                                            data-testid="calendar_draft_start"
                                            @pointerdown="onDraftPointerDown($event, 'start')">
                                            <span
                                                class="block h-3.5 w-3.5 rounded-full border-2 border-[#8ab4f8] bg-default-background"></span>
                                        </div>
                                        <div
                                            class="fc-draft-handle absolute -bottom-4 right-0 h-8 w-10 pointer-events-auto touch-none flex items-center justify-center"
                                            data-testid="calendar_draft_end"
                                            @pointerdown="onDraftPointerDown($event, 'end')">
                                            <span
                                                class="block h-3.5 w-3.5 rounded-full border-2 border-[#8ab4f8] bg-default-background"></span>
                                        </div>
                                    </div>
                                    <svg
                                        v-if="planLinkLines.length > 0"
                                        class="absolute inset-0 w-full h-full pointer-events-none z-[31] overflow-visible"
                                        data-testid="plan_link_lines"
                                        aria-hidden="true">
                                        <path
                                            v-for="line in planLinkLines"
                                            :key="line.key"
                                            :d="line.path"
                                            fill="none"
                                            stroke="#3b82f6"
                                            stroke-width="2"
                                            stroke-linecap="round"
                                            stroke-dasharray="1 5" />
                                    </svg>
                                </div>
                            </div>
                        </div>
                    </div>
                </ContextMenuTrigger>

                <ContextMenuContent class="min-w-[160px]">
                    <template v-if="contextMenuInPlan && contextMenuPlanItem">
                        <ContextMenuItem
                            class="space-x-3"
                            @select="openPlanItem(contextMenuPlanItem)">
                            <PencilIcon class="w-4 h-4 text-icon-default" />
                            <span>{{ contextMenuPlanItem.is_external ? 'Open' : 'Edit' }}</span>
                        </ContextMenuItem>
                        <ContextMenuItem
                            v-if="!contextMenuPlanItem.all_day"
                            class="space-x-3"
                            @select="trackPlanItem(contextMenuPlanItem)">
                            <PlayIcon class="w-4 h-4 text-icon-default" />
                            <span>Track this</span>
                        </ContextMenuItem>
                        <template v-if="!contextMenuPlanItem.is_external">
                            <ContextMenuSeparator />
                            <ContextMenuItem
                                class="space-x-3 text-destructive"
                                @select="planActions?.deleteItem(contextMenuPlanItem.id)">
                                <TrashIcon class="w-4 h-4 text-icon-default" />
                                <span>Delete</span>
                            </ContextMenuItem>
                        </template>
                    </template>
                    <template v-else-if="contextMenuInPlan">
                        <ContextMenuItem
                            class="space-x-3"
                            @select="
                                contextMenuPlanTime &&
                                openNewPlanItem(contextMenuPlanTime.start, contextMenuPlanTime.end)
                            ">
                            <PlusIcon class="w-4 h-4 text-icon-default" />
                            <span>Add Plan Item</span>
                        </ContextMenuItem>
                    </template>
                    <template v-else-if="contextMenuTimeEntry && contextMenuTimeEntry.end !== null">
                        <ContextMenuItem class="space-x-3" @select="handleContextEdit()">
                            <PencilIcon class="w-4 h-4 text-icon-default" />
                            <span>Edit</span>
                        </ContextMenuItem>
                        <!-- Duplicate/Split create a new entry of the same type, which the
                             server rejects for breaks when breaks are disabled -->
                        <ContextMenuItem
                            v-if="contextMenuTimeEntry.type !== 'break' || breaksEnabled"
                            class="space-x-3"
                            @select="handleContextDuplicate()">
                            <DocumentDuplicateIcon class="w-4 h-4 text-icon-default" />
                            <span>Duplicate</span>
                        </ContextMenuItem>
                        <ContextMenuItem
                            v-if="contextMenuTimeEntry.type !== 'break' || breaksEnabled"
                            class="space-x-3"
                            @select="handleContextSplit()">
                            <ScissorsIcon class="w-4 h-4 text-icon-default" />
                            <span>Split</span>
                        </ContextMenuItem>
                        <template v-if="planActions && contextMenuTimeEntry.type !== 'break'">
                            <ContextMenuItem
                                v-if="contextMenuLinkedPlanItem"
                                class="space-x-3"
                                @select="handleContextUnlink()">
                                <LinkSlashIcon class="w-4 h-4 text-icon-default" />
                                <span>Unlink from Plan Item</span>
                            </ContextMenuItem>
                            <ContextMenuItem v-else class="space-x-3" @select="handleContextLink()">
                                <LinkIcon class="w-4 h-4 text-icon-default" />
                                <span>Link to Plan Item</span>
                            </ContextMenuItem>
                        </template>
                        <ContextMenuSeparator />
                        <ContextMenuItem
                            class="space-x-3 text-destructive"
                            @select="handleContextDelete()">
                            <TrashIcon class="w-4 h-4 text-icon-default" />
                            <span>Delete</span>
                        </ContextMenuItem>
                    </template>
                    <template v-else-if="contextMenuTimeEntry && contextMenuTimeEntry.end === null">
                        <ContextMenuItem class="space-x-3" @select="handleContextStop()">
                            <StopIcon class="w-4 h-4 text-icon-default" />
                            <span>Stop</span>
                        </ContextMenuItem>
                        <ContextMenuSeparator />
                        <ContextMenuItem
                            class="space-x-3 text-destructive"
                            @select="handleContextDiscard()">
                            <XMarkIcon class="w-4 h-4 text-icon-default" />
                            <span>Discard</span>
                        </ContextMenuItem>
                    </template>
                    <template v-else>
                        <ContextMenuItem class="space-x-3" @select="handleContextCreate()">
                            <PlusIcon class="w-4 h-4 text-icon-default" />
                            <span>Create Time Entry</span>
                        </ContextMenuItem>
                        <ContextMenuItem
                            v-if="breaksEnabled"
                            class="space-x-3"
                            @select="handleContextCreateBreak()">
                            <Coffee class="w-4 h-4 text-icon-default" />
                            <span>Add Break</span>
                        </ContextMenuItem>
                    </template>
                </ContextMenuContent>
            </ContextMenu>
        </template>
    </div>
</template>

<style scoped>
.fc-header-scroll {
    overflow-y: auto;
    scrollbar-width: thin;
    scrollbar-gutter: stable;
    scrollbar-color: transparent transparent;
}
.fc-header-scroll::-webkit-scrollbar {
    width: 8px;
}
.fc-header-scroll::-webkit-scrollbar-track {
    background: transparent;
}
.fc-header-scroll::-webkit-scrollbar-thumb {
    background-color: transparent;
}

/* Fork: horizontal swipes are prev/next; the scroller is a scroll container, so it needs its own touch-action */
.fc-phone,
.fc-phone .fc-scroller {
    touch-action: pan-y;
}
/* Fork: the neighbour days of the phone pager sit beside the day, outside the visible area */
.fc-phone .fc-scroller,
.fc-phone .fc-header-scroll {
    overflow-x: hidden;
}
.fc-scroller {
    overflow-y: auto;
    flex: 1;
    min-height: 0;
    scrollbar-width: thin;
    scrollbar-color: var(--muted-foreground) transparent;
    scrollbar-gutter: stable;
}
.fc-scroller::-webkit-scrollbar {
    width: 8px;
}
.fc-scroller::-webkit-scrollbar-track {
    background: transparent;
}
.fc-scroller::-webkit-scrollbar-thumb {
    background-color: var(--muted-foreground);
    border-radius: 4px;
}
.fc-scroller::-webkit-scrollbar-thumb:hover {
    background-color: var(--foreground);
}
</style>

<style>
/* Fork: on phones a finger on an entry scrolls the day like anywhere else; moving an entry takes a long press
   (the desktop drag needs touch-action: none on the entries) */
.fc-phone .fc-event {
    touch-action: pan-y;
}
.fc-phone {
    -webkit-touch-callout: none;
}
.fc-phone .fc-event-lifted {
    box-shadow: 0 6px 20px rgba(0, 0, 0, 0.5);
    transform: scale(1.02);
}
/* Fork: connection between a plan item and its tracked time */
.fc-event.fc-event-link-highlight {
    box-shadow:
        0 0 0 2px #3b82f6,
        var(--theme-shadow-dropdown);
    z-index: 30 !important;
}
.fc-event.fc-event-linked::after {
    content: '';
    position: absolute;
    top: 3px;
    right: 3px;
    width: 6px;
    height: 6px;
    border-radius: 9999px;
    background: #3b82f6;
    box-shadow: 0 0 0 1.5px rgba(255, 255, 255, 0.7);
    pointer-events: none;
}
body.fc-plan-moving,
body.fc-plan-moving * {
    cursor: grabbing !important;
}

body.fc-resizing-active,
body.fc-resizing-active * {
    cursor: row-resize !important;
}
</style>
