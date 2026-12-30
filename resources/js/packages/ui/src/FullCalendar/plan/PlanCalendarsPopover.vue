<script setup lang="ts">
import { computed } from 'vue';
import { CalendarDaysIcon } from '@heroicons/vue/20/solid';
import { Popover, PopoverContent, PopoverTrigger, Button } from '../..';
import type { Project } from '@/packages/api/src';
import type { PlanCalendar, PlanCalendarBody } from './planTypes';
import PlanCalendarsPanel from './PlanCalendarsPanel.vue';

const props = defineProps<{
    calendars: PlanCalendar[];
    projects: Project[];
    createCalendar: (body: PlanCalendarBody) => Promise<PlanCalendar | undefined>;
    updateCalendar: (id: string, body: PlanCalendarBody) => Promise<PlanCalendar | undefined>;
    deleteCalendar: (id: string) => Promise<void>;
    syncCalendar: (id: string) => Promise<void>;
}>();

const hasSyncError = computed(() => props.calendars.some((c) => c.last_sync_status === 'error'));
</script>

<template>
    <Popover>
        <PopoverTrigger as-child>
            <Button
                variant="outline"
                size="sm"
                aria-label="Plan calendars"
                class="h-8 px-2 gap-1.5 relative"
                data-testid="plan_calendars_button">
                <CalendarDaysIcon class="h-4 w-4 text-muted-foreground" />
                <span class="hidden md:inline">Calendars</span>
                <span
                    v-if="hasSyncError"
                    class="absolute -top-1 -right-1 h-2.5 w-2.5 rounded-full bg-red-500"
                    title="A calendar could not be imported"></span>
            </Button>
        </PopoverTrigger>
        <PopoverContent align="end" class="w-[22rem] max-w-[calc(100vw-1rem)] p-4">
            <PlanCalendarsPanel v-bind="props" />
        </PopoverContent>
    </Popover>
</template>
