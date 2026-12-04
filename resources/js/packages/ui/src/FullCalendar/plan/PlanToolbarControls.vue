<script setup lang="ts">
import PlanCalendarsPopover from './PlanCalendarsPopover.vue';
import type { Project } from '@/packages/api/src';
import type { PlanCalendar, PlanCalendarBody, PlanColumns } from './planTypes';

defineProps<{
    columns: PlanColumns;
    calendars: PlanCalendar[];
    projects: Project[];
    createCalendar: (body: PlanCalendarBody) => Promise<PlanCalendar | undefined>;
    updateCalendar: (id: string, body: PlanCalendarBody) => Promise<PlanCalendar | undefined>;
    deleteCalendar: (id: string) => Promise<void>;
    syncCalendar: (id: string) => Promise<void>;
}>();

const emit = defineEmits<{
    'update:columns': [value: PlanColumns];
}>();

const options: { value: PlanColumns; label: string; title: string }[] = [
    { value: 'plan', label: 'Plan', title: 'Only the plan: a pure calendar' },
    { value: 'both', label: 'Both', title: 'Plan and tracked time side by side' },
    { value: 'tracked', label: 'Tracked', title: 'Only tracked time: a pure timesheet' },
];
</script>

<template>
    <div class="flex items-center gap-1">
        <div
            class="flex items-center rounded-md border border-border overflow-hidden h-8 text-xs"
            role="group"
            aria-label="Columns"
            data-testid="plan_columns_toggle">
            <button
                v-for="option in options"
                :key="option.value"
                type="button"
                class="px-2 h-full font-medium"
                :class="
                    columns === option.value
                        ? 'bg-secondary text-text-primary'
                        : 'text-muted-foreground hover:text-text-primary'
                "
                :title="option.title"
                :aria-pressed="columns === option.value"
                :data-testid="'plan_columns_' + option.value"
                @click="emit('update:columns', option.value)">
                {{ option.label }}
            </button>
        </div>
        <PlanCalendarsPopover
            :calendars="calendars"
            :projects="projects"
            :create-calendar="createCalendar"
            :update-calendar="updateCalendar"
            :delete-calendar="deleteCalendar"
            :sync-calendar="syncCalendar" />
    </div>
</template>
