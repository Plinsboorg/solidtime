import { onUnmounted, ref, type ComputedRef, type Ref } from 'vue';
import type { Dayjs } from 'dayjs';
import { getLocalizedDayJs, getLocalizedDayJsFromMinutes } from '../../utils/time';
import type { CalendarSettings } from '../calendarSettings';
import { DRAG_THRESHOLD, slotHeight } from '../calendarTypes';
import type { PlanItem, PlanItemBody } from './planTypes';

type Mode = 'move' | 'resize-start' | 'resize-end';

/**
 * Pointer interactions of the Plan column: drag to move, drag an edge to resize, drag on an empty area to create.
 * With a mouse or pen everything is a drag. With touch a drag scrolls the page, so a tap opens/creates instead
 * and times are changed in the dialog.
 */
export function usePlanInteractions(params: {
    calendarSettings: Ref<CalendarSettings>;
    viewDays: ComputedRef<Dayjs[]>;
    totalGridHeight: ComputedRef<number>;
    pixelsToMinutesFromMidnight: (px: number) => number;
    getDayFromClientX: (clientX: number) => string | null;
    clientYToGridPixels: (clientY: number) => number;
    updateItem: (id: string, body: PlanItemBody) => Promise<unknown>;
    onClickItem: (item: PlanItem) => void;
    onCreate: (start: Dayjs, end: Dayjs) => void;
}) {
    /** Live start/end of the item that is being moved or resized (and until the saved data arrives) */
    const overrides = ref<Map<string, { start: string; end: string }>>(new Map());
    const activeItemId = ref<string | null>(null);
    const isInteracting = ref(false);

    // Selection of a new item
    const isSelecting = ref(false);
    const selectionDay = ref<string | null>(null);
    const selectionTop = ref(0);
    const selectionHeight = ref(0);

    let mode: Mode | null = null;
    let item: PlanItem | null = null;
    let startClientX = 0;
    let startClientY = 0;
    let startGridY = 0;
    let startDayStr = '';
    let moved = false;
    let selectionStartY = 0;
    let touchTap: { x: number; y: number; time: number } | null = null;

    function snapMinutes(): number {
        return params.calendarSettings.value.snapMinutes;
    }

    function snapPx(): number {
        const s = params.calendarSettings.value;
        return (s.snapMinutes / s.slotMinutes) * slotHeight.value;
    }

    function timeAt(clientX: number, clientY: number, round: (n: number) => number): Dayjs | null {
        const dayStr = params.getDayFromClientX(clientX);
        if (!dayStr) return null;
        const minutes = params.pixelsToMinutesFromMidnight(params.clientYToGridPixels(clientY));
        const snap = snapMinutes();
        const snapped = Math.max(0, Math.min(24 * 60, round(minutes / snap) * snap));
        return getLocalizedDayJsFromMinutes(dayStr, snapped);
    }

    function dayIndex(dayStr: string | null): number {
        if (!dayStr) return -1;
        return params.viewDays.value.findIndex((d) => d.format('YYYY-MM-DD') === dayStr);
    }

    function setOverride(id: string, start: Dayjs, end: Dayjs) {
        const next = new Map(overrides.value);
        next.set(id, { start: start.utc().format(), end: end.utc().format() });
        overrides.value = next;
    }

    function clearOverrides() {
        if (overrides.value.size > 0) {
            overrides.value = new Map();
        }
    }

    function addDragListeners() {
        document.addEventListener('pointermove', onPointerMove);
        document.addEventListener('pointerup', onPointerUp);
        document.addEventListener('pointercancel', onPointerCancel);
    }

    function removeDragListeners() {
        document.removeEventListener('pointermove', onPointerMove);
        document.removeEventListener('pointerup', onPointerUp);
        document.removeEventListener('pointercancel', onPointerCancel);
    }

    function onItemPointerDown(e: PointerEvent, planItem: PlanItem, edge?: 'start' | 'end') {
        if (e.button !== 0) return;
        e.stopPropagation();
        if (e.pointerType === 'touch') {
            // Touch: a tap opens the item (handled by the click event), a drag scrolls. A long press on a phone
            // comes back here as a mouse-like press (fork: TimeEntryCalendar startPhoneLongPress).
            return;
        }
        e.preventDefault();
        item = planItem;
        mode = edge === 'start' ? 'resize-start' : edge === 'end' ? 'resize-end' : 'move';
        startClientX = e.clientX;
        startClientY = e.clientY;
        startGridY = params.clientYToGridPixels(e.clientY);
        startDayStr = params.getDayFromClientX(e.clientX) ?? '';
        moved = false;
        addDragListeners();
    }

    function onPointerMove(e: PointerEvent) {
        if (!item || !mode) return;
        if (!moved) {
            const distance = Math.hypot(e.clientX - startClientX, e.clientY - startClientY);
            if (distance < DRAG_THRESHOLD) return;
            if (item.is_external) {
                // Imported items can not be moved here
                return;
            }
            moved = true;
            isInteracting.value = true;
            activeItemId.value = item.id;
            document.body.classList.add(mode === 'move' ? 'fc-plan-moving' : 'fc-resizing-active');
        }

        const originalStart = getLocalizedDayJs(item.start);
        const originalEnd = getLocalizedDayJs(item.end);
        const snap = snapMinutes();

        if (mode === 'move') {
            const s = params.calendarSettings.value;
            const deltaPx = params.clientYToGridPixels(e.clientY) - startGridY;
            const deltaMinutes =
                Math.round(((deltaPx / slotHeight.value) * s.slotMinutes) / snap) * snap;
            const from = dayIndex(startDayStr);
            const to = dayIndex(params.getDayFromClientX(e.clientX));
            const deltaDays = from >= 0 && to >= 0 ? to - from : 0;
            const duration = originalEnd.diff(originalStart, 'minute');
            const newStart = originalStart.add(deltaDays, 'day').add(deltaMinutes, 'minute');
            setOverride(item.id, newStart, newStart.add(duration, 'minute'));
        } else if (mode === 'resize-end') {
            const pointer = timeAt(e.clientX, e.clientY, Math.round);
            if (!pointer) return;
            const minEnd = originalStart.add(snap, 'minute');
            setOverride(item.id, originalStart, pointer.isAfter(minEnd) ? pointer : minEnd);
        } else {
            const pointer = timeAt(e.clientX, e.clientY, Math.round);
            if (!pointer) return;
            const maxStart = originalEnd.subtract(snap, 'minute');
            setOverride(item.id, pointer.isBefore(maxStart) ? pointer : maxStart, originalEnd);
        }
    }

    async function onPointerUp() {
        removeDragListeners();
        document.body.classList.remove('fc-plan-moving', 'fc-resizing-active');
        const current = item;
        const wasMoved = moved;
        item = null;
        mode = null;
        moved = false;
        isInteracting.value = false;
        activeItemId.value = null;
        if (!current) return;

        if (!wasMoved) {
            params.onClickItem(current);
            return;
        }
        const override = overrides.value.get(current.id);
        if (!override || (override.start === current.start && override.end === current.end)) {
            clearOverrides();
            return;
        }
        try {
            await params.updateItem(current.id, {
                start: toApiDate(override.start),
                end: toApiDate(override.end),
            });
        } finally {
            // The saved item arrives with the refreshed data; until then the override keeps the box in place
            setTimeout(clearOverrides, 600);
        }
    }

    function onPointerCancel() {
        removeDragListeners();
        document.body.classList.remove('fc-plan-moving', 'fc-resizing-active');
        item = null;
        mode = null;
        moved = false;
        isInteracting.value = false;
        activeItemId.value = null;
        clearOverrides();
    }

    /** Touch devices do not get pointer-drag on items, a plain click opens them. */
    function onItemClick(e: MouseEvent, planItem: PlanItem) {
        if ((e as PointerEvent).pointerType === 'touch') {
            params.onClickItem(planItem);
        }
    }

    function onColumnPointerDown(e: PointerEvent) {
        if (e.button !== 0) return;
        const target = e.target as HTMLElement;
        if (target.closest('[data-plan-id]')) return;
        const dayStr = params.getDayFromClientX(e.clientX);
        if (!dayStr) return;

        if (e.pointerType === 'touch') {
            touchTap = { x: e.clientX, y: e.clientY, time: Date.now() };
            document.addEventListener('pointerup', onTouchUp);
            document.addEventListener('pointercancel', onTouchCancel);
            return;
        }

        e.preventDefault();
        const px = snapPx();
        selectionStartY = Math.floor(params.clientYToGridPixels(e.clientY) / px) * px;
        selectionDay.value = dayStr;
        selectionTop.value = selectionStartY;
        selectionHeight.value = px;
        isSelecting.value = true;
        document.addEventListener('pointermove', onSelectionMove);
        document.addEventListener('pointerup', onSelectionUp);
    }

    function onSelectionMove(e: PointerEvent) {
        if (!isSelecting.value) return;
        const px = snapPx();
        const max = params.totalGridHeight.value;
        const gridY = params.clientYToGridPixels(e.clientY);
        if (gridY >= selectionStartY) {
            const end = Math.min(max, Math.ceil(gridY / px) * px);
            selectionTop.value = selectionStartY;
            selectionHeight.value = Math.max(px, end - selectionStartY);
        } else {
            const start = Math.max(0, Math.floor(gridY / px) * px);
            selectionTop.value = start;
            selectionHeight.value = Math.max(px, selectionStartY + px - start);
        }
    }

    function onSelectionUp() {
        document.removeEventListener('pointermove', onSelectionMove);
        document.removeEventListener('pointerup', onSelectionUp);
        if (!isSelecting.value || !selectionDay.value) return;
        isSelecting.value = false;
        const snap = snapMinutes();
        const startMin =
            Math.round(params.pixelsToMinutesFromMidnight(selectionTop.value) / snap) * snap;
        let endMin =
            Math.round(
                params.pixelsToMinutesFromMidnight(selectionTop.value + selectionHeight.value) /
                    snap
            ) * snap;
        // A single click creates an item of at least 30 minutes
        if (endMin - startMin <= snap) {
            endMin = startMin + Math.max(30, snap);
        }
        params.onCreate(
            getLocalizedDayJsFromMinutes(selectionDay.value, startMin).utc(),
            getLocalizedDayJsFromMinutes(selectionDay.value, endMin).utc()
        );
    }

    function onTouchUp(e: PointerEvent) {
        document.removeEventListener('pointerup', onTouchUp);
        document.removeEventListener('pointercancel', onTouchCancel);
        const tap = touchTap;
        touchTap = null;
        if (!tap) return;
        if (Date.now() - tap.time > 500 || Math.hypot(e.clientX - tap.x, e.clientY - tap.y) > 10) {
            return;
        }
        const start = timeAt(tap.x, tap.y, Math.floor);
        if (!start) return;
        params.onCreate(start.utc(), start.add(1, 'hour').utc());
    }

    function onTouchCancel() {
        document.removeEventListener('pointerup', onTouchUp);
        document.removeEventListener('pointercancel', onTouchCancel);
        touchTap = null;
    }

    function clearSelection() {
        selectionDay.value = null;
        isSelecting.value = false;
    }

    onUnmounted(() => {
        removeDragListeners();
        document.removeEventListener('pointermove', onSelectionMove);
        document.removeEventListener('pointerup', onSelectionUp);
        document.removeEventListener('pointerup', onTouchUp);
        document.removeEventListener('pointercancel', onTouchCancel);
        document.body.classList.remove('fc-plan-moving', 'fc-resizing-active');
    });

    return {
        overrides,
        activeItemId,
        isInteracting,
        isSelecting,
        selectionDay,
        selectionTop,
        selectionHeight,
        onItemPointerDown,
        onItemClick,
        onColumnPointerDown,
        clearSelection,
        clearOverrides,
    };
}

/** API datetime format: "2026-01-05T10:00:00Z" */
export function toApiDate(value: string | Dayjs): string {
    return (typeof value === 'string' ? getLocalizedDayJs(value) : value)
        .utc()
        .format('YYYY-MM-DDTHH:mm:ss[Z]');
}
