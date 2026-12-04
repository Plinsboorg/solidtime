<script setup lang="ts">
import { computed } from 'vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import { getDayJsInstance, getLocalizedDayJs } from '@/packages/ui/src/utils/time';
import type { TimeEntry } from '@/packages/api/src';
import type { PlanCalendar, PlanItem } from './planTypes';

const show = defineModel('show', { default: false });

const props = defineProps<{
    timeEntry: TimeEntry | null;
    planItems: PlanItem[];
    calendars: PlanCalendar[];
    linkTimeEntry: (planItemId: string, timeEntryId: string) => Promise<void>;
    formatTime: (iso: string) => string;
}>();

/** Plan items around the time entry, the closest first */
const candidates = computed(() => {
    const entry = props.timeEntry;
    if (!entry) return [];
    const entryStart = getDayJsInstance()(entry.start);
    return props.planItems
        .filter((item) => {
            const distance = Math.abs(getDayJsInstance()(item.start).diff(entryStart, 'hour'));
            return distance <= 72;
        })
        .sort(
            (a, b) =>
                Math.abs(getDayJsInstance()(a.start).diff(entryStart)) -
                Math.abs(getDayJsInstance()(b.start).diff(entryStart))
        )
        .slice(0, 30);
});

function color(item: PlanItem): string {
    return props.calendars.find((c) => c.id === item.calendar_id)?.color ?? '#3b82f6';
}

function when(item: PlanItem): string {
    if (item.all_day) {
        return `${getDayJsInstance().utc(item.start).format('ddd D MMM')}, all day`;
    }
    return `${getLocalizedDayJs(item.start).format('ddd D MMM')}, ${props.formatTime(item.start)} – ${props.formatTime(item.end)}`;
}

async function choose(item: PlanItem) {
    if (!props.timeEntry) return;
    await props.linkTimeEntry(item.id, props.timeEntry.id);
    show.value = false;
}
</script>

<template>
    <DialogModal closeable :show="show" max-width="lg" @close="show = false">
        <template #title>Link to plan item</template>
        <template #content>
            <div v-if="timeEntry" class="pb-3">
                Which plan item is this time entry for?
                <span class="text-text-primary">
                    {{ timeEntry.description || 'No description' }},
                    {{ formatTime(timeEntry.start) }}
                    <template v-if="timeEntry.end"> – {{ formatTime(timeEntry.end) }}</template>
                </span>
            </div>
            <div v-if="candidates.length === 0" class="text-muted-foreground">
                There are no plan items within three days of this time entry.
            </div>
            <ul v-else class="space-y-1 max-h-[50vh] overflow-y-auto">
                <li v-for="item in candidates" :key="item.id">
                    <button
                        type="button"
                        class="flex w-full items-center gap-2 rounded-md border border-border px-2 py-1.5 text-left hover:bg-secondary"
                        data-testid="plan_link_candidate"
                        @click="choose(item)">
                        <span
                            class="inline-block h-2.5 w-2.5 shrink-0 rounded-full"
                            :style="{ backgroundColor: color(item) }"></span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-text-primary">{{ item.title }}</span>
                            <span class="block text-xs text-muted-foreground">{{
                                when(item)
                            }}</span>
                        </span>
                    </button>
                </li>
            </ul>
        </template>
        <template #footer>
            <SecondaryButton @click="show = false">Cancel</SecondaryButton>
        </template>
    </DialogModal>
</template>
