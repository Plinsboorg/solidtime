import { computed, nextTick, onMounted, onUnmounted, ref, watch, type Ref } from 'vue';
import type { PlanItem } from './planTypes';

export interface PlanLinkLine {
    key: string;
    path: string;
}

/**
 * Shows which plan item and which time entries belong together.
 * Hovering (or, on touch screens, tapping the badge of) a linked plan item or time entry highlights the whole
 * connection, lets everything else step back and draws a line between the boxes that are on screen.
 */
export function usePlanLinks(params: {
    planItems: () => PlanItem[];
    /** The element that contains both columns; lines are drawn in its coordinate system */
    containerRef: Ref<HTMLElement | null>;
    enabled: () => boolean;
}) {
    const hoveredPlanId = ref<string | null>(null);
    const pinnedPlanId = ref<string | null>(null);
    const lines = ref<PlanLinkLine[]>([]);

    const planIdByTimeEntryId = computed(() => {
        const map = new Map<string, string>();
        for (const item of params.planItems()) {
            for (const timeEntryId of item.time_entry_ids) {
                map.set(timeEntryId, item.id);
            }
        }
        return map;
    });

    const linkedTimeEntryIds = computed(() => new Set(planIdByTimeEntryId.value.keys()));

    const activePlanItem = computed<PlanItem | null>(() => {
        if (!params.enabled()) return null;
        const id = hoveredPlanId.value ?? pinnedPlanId.value;
        if (!id) return null;
        const item = params.planItems().find((i) => i.id === id);
        return item && item.time_entry_ids.length > 0 ? item : null;
    });

    const highlightedPlanIds = computed(
        () => new Set(activePlanItem.value ? [activePlanItem.value.id] : [])
    );
    const highlightedTimeEntryIds = computed(
        () => new Set(activePlanItem.value?.time_entry_ids ?? [])
    );
    const hasHighlight = computed(() => activePlanItem.value !== null);

    function hoverPlanItem(item: PlanItem | null) {
        hoveredPlanId.value = item && item.time_entry_ids.length > 0 ? item.id : null;
    }

    function hoverTimeEntry(timeEntryId: string | null) {
        hoveredPlanId.value = timeEntryId
            ? (planIdByTimeEntryId.value.get(timeEntryId) ?? null)
            : null;
    }

    function togglePin(item: PlanItem) {
        pinnedPlanId.value = pinnedPlanId.value === item.id ? null : item.id;
    }

    function clearPin() {
        pinnedPlanId.value = null;
    }

    function computeLines() {
        const container = params.containerRef.value;
        const item = activePlanItem.value;
        if (!container || !item) {
            lines.value = [];
            return;
        }
        const origin = container.getBoundingClientRect();
        const planBoxes = Array.from(
            container.querySelectorAll<HTMLElement>(`[data-plan-id="${item.id}"]`)
        );
        if (planBoxes.length === 0) {
            lines.value = [];
            return;
        }
        const result: PlanLinkLine[] = [];
        for (const timeEntryId of item.time_entry_ids) {
            const entryBoxes = container.querySelectorAll<HTMLElement>(
                `[data-event-id="${timeEntryId}"]`
            );
            entryBoxes.forEach((entryBox, index) => {
                const entryRect = entryBox.getBoundingClientRect();
                if (entryRect.width === 0) return;
                const entryY = entryRect.top + Math.min(entryRect.height / 2, 12) - origin.top;
                // Connect to the plan box that is closest to the time entry
                let best: DOMRect | null = null;
                let bestDistance = Infinity;
                for (const planBox of planBoxes) {
                    const rect = planBox.getBoundingClientRect();
                    if (rect.width === 0) continue;
                    const distance =
                        Math.abs(rect.left - entryRect.left) + Math.abs(rect.top - entryRect.top);
                    if (distance < bestDistance) {
                        bestDistance = distance;
                        best = rect;
                    }
                }
                if (!best) return;
                const planY = best.top + Math.min(best.height / 2, 12) - origin.top;
                const planOnLeft = best.left <= entryRect.left;
                const x1 = (planOnLeft ? best.right : best.left) - origin.left;
                const x2 = (planOnLeft ? entryRect.left : entryRect.right) - origin.left;
                const bend = Math.max(16, Math.abs(x2 - x1) / 2) * (planOnLeft ? 1 : -1);
                result.push({
                    key: `${timeEntryId}-${index}`,
                    path: `M ${x1} ${planY} C ${x1 + bend} ${planY}, ${x2 - bend} ${entryY}, ${x2} ${entryY}`,
                });
            });
        }
        lines.value = result;
    }

    watch(
        [activePlanItem, () => params.planItems()],
        () => {
            nextTick(computeLines);
        },
        { flush: 'post' }
    );

    function onResize() {
        if (activePlanItem.value) {
            computeLines();
        }
    }

    onMounted(() => window.addEventListener('resize', onResize));
    onUnmounted(() => window.removeEventListener('resize', onResize));

    return {
        lines,
        planIdByTimeEntryId,
        linkedTimeEntryIds,
        highlightedPlanIds,
        highlightedTimeEntryIds,
        hasHighlight,
        pinnedPlanId,
        hoverPlanItem,
        hoverTimeEntry,
        togglePin,
        clearPin,
        computeLines,
    };
}
