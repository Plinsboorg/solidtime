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
} from 'vue';
import { useLocalStorage } from '@vueuse/core';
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
import { SLOT_HEIGHT, TIME_AXIS_WIDTH, type DayEvent } from './calendarTypes';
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
import { formatTime } from '../utils/time';
import PlanDayColumn from './plan/PlanDayColumn.vue';
import PlanItemModal from './plan/PlanItemModal.vue';
import PlanToolbarControls from './plan/PlanToolbarControls.vue';
import PlanLinkTimeEntryModal from './plan/PlanLinkTimeEntryModal.vue';
import { usePlanEvents } from './plan/usePlanEvents';
import { usePlanInteractions } from './plan/usePlanInteractions';
import { usePlanLinks } from './plan/usePlanLinks';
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
    viewDays,
    rangeLabel,
    emitDatesChange,
    handlePrev,
    handleNext,
    handleToday,
    handleChangeView,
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

const scrollToCurrentTime = () => {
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
    if (planEnabled.value && typeof window !== 'undefined' && window.innerWidth < 640) {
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
    <div class="w-full relative h-full flex-1 flex flex-col overflow-hidden min-h-0">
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
            <CalendarToolbar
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
                    <div
                        ref="rootRef"
                        class="fc h-full flex flex-col bg-default-background text-foreground font-inherit border border-border border-l-transparent overflow-hidden">
                        <div
                            class="fc-header-scroll flex border-b border-border shrink-0 sticky top-0 z-10 bg-default-background">
                            <div
                                class="shrink-0 bg-default-background border-r border-border"
                                :style="{
                                    width: TIME_AXIS_WIDTH + 'px',
                                    minWidth: TIME_AXIS_WIDTH + 'px',
                                }"></div>
                            <div
                                class="grid flex-1 min-w-0"
                                :style="{
                                    gridTemplateColumns:
                                        'repeat(' + viewDays.length + ', minmax(0, 1fr))',
                                }">
                                <div
                                    v-for="day in viewDays"
                                    :key="day.format('YYYY-MM-DD')"
                                    class="fc-col-header-cell min-w-0 border-r border-border px-2 py-3 bg-default-background text-center"
                                    :class="{
                                        'bg-secondary': isToday(day),
                                        'fc-day-today': isToday(day),
                                    }"
                                    :data-date="day.format('YYYY-MM-DD')">
                                    <FullCalendarDayHeader
                                        :date="day"
                                        :is-today="isToday(day)"
                                        :total-seconds="dailyTotals[day.format('YYYY-MM-DD')] || 0"
                                        :break-seconds="
                                            dailyBreakTotals[day.format('YYYY-MM-DD')] || 0
                                        " />
                                    <div
                                        v-if="showPlan && showTracked"
                                        class="grid-cols-2 text-[0.625rem] uppercase tracking-wide text-muted-foreground mt-1 -mb-2"
                                        :class="
                                            activeView === 'timeGridDay' ? 'grid' : 'hidden sm:grid'
                                        "
                                        data-testid="plan_column_labels">
                                        <span>Plan</span>
                                        <span>Tracked</span>
                                    </div>
                                    <div
                                        v-if="showPlan && planHasAllDayItems"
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
                        </div>

                        <div ref="scrollerRef" class="fc-scroller">
                            <div class="flex min-w-0">
                                <div
                                    class="shrink-0 bg-default-background border-r border-border"
                                    :style="{
                                        width: TIME_AXIS_WIDTH + 'px',
                                        minWidth: TIME_AXIS_WIDTH + 'px',
                                    }">
                                    <div
                                        v-for="slot in slots"
                                        :key="slot.time"
                                        class="fc-timegrid-slot fc-timegrid-slot-label relative text-right border-t border-border pr-1.5 pt-2 box-border"
                                        :class="{
                                            'fc-timegrid-slot-minor border-t-transparent':
                                                !slot.isHour,
                                        }"
                                        :data-time="slot.time"
                                        :style="{ height: SLOT_HEIGHT + 'px' }">
                                        <span
                                            v-if="slot.isHour"
                                            class="fc-timegrid-slot-label-cushion text-[0.8125rem] text-muted-foreground leading-none block font-light">
                                            {{ formatSlotLabel(slot.minutes / 60) }}
                                        </span>
                                    </div>
                                </div>

                                <div
                                    ref="gridAreaRef"
                                    class="flex-1 min-w-0 relative"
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
                                                    !slot.isHour,
                                            }"
                                            :data-time="slot.time"
                                            :style="{ height: SLOT_HEIGHT + 'px' }"></div>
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
                                                        (showPlanItemModal && !selectedPlanItem)) &&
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
                                                    isSelecting || showCreateTimeEntryModal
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
