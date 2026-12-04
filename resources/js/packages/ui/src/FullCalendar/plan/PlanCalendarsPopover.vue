<script setup lang="ts">
import { computed, ref } from 'vue';
import {
    ArrowPathIcon,
    CalendarDaysIcon,
    ExclamationTriangleIcon,
    EyeIcon,
    EyeSlashIcon,
    PencilIcon,
    PlusIcon,
    TrashIcon,
} from '@heroicons/vue/20/solid';
import { Popover, PopoverContent, PopoverTrigger, Button } from '../..';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../..';
import { Field, FieldLabel } from '../../field';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import { getLocalizedDayJs } from '@/packages/ui/src/utils/time';
import type { Project } from '@/packages/api/src';
import type { PlanCalendar, PlanCalendarBody } from './planTypes';

const props = defineProps<{
    calendars: PlanCalendar[];
    projects: Project[];
    createCalendar: (body: PlanCalendarBody) => Promise<PlanCalendar | undefined>;
    updateCalendar: (id: string, body: PlanCalendarBody) => Promise<PlanCalendar | undefined>;
    deleteCalendar: (id: string) => Promise<void>;
    syncCalendar: (id: string) => Promise<void>;
}>();

const COLORS = [
    '#3b82f6',
    '#0ea5e9',
    '#14b8a6',
    '#22c55e',
    '#eab308',
    '#f97316',
    '#ef4444',
    '#ec4899',
    '#a855f7',
    '#78909c',
];
const NO_PROJECT = 'none';

const open = ref(false);
/** null: list, 'new': add form, otherwise the ID of the calendar that is edited */
const editing = ref<string | null>(null);
const busy = ref(false);
const syncing = ref<string | null>(null);
const confirmDelete = ref<string | null>(null);

const form = ref({
    name: '',
    color: COLORS[0]!,
    source: 'local' as 'local' | 'ics',
    ics_url: '',
    project_id: NO_PROJECT,
});

const editedCalendar = computed(() => props.calendars.find((c) => c.id === editing.value));
const activeProjects = computed(() => props.projects.filter((p) => !p.is_archived));
const hasSyncError = computed(() => props.calendars.some((c) => c.last_sync_status === 'error'));

function startCreate(source: 'local' | 'ics') {
    const used = new Set(props.calendars.map((c) => c.color));
    form.value = {
        name: '',
        color: COLORS.find((c) => !used.has(c)) ?? COLORS[0]!,
        source,
        ics_url: '',
        project_id: NO_PROJECT,
    };
    editing.value = 'new';
}

function startEdit(calendar: PlanCalendar) {
    form.value = {
        name: calendar.name,
        color: calendar.color,
        source: calendar.source,
        ics_url: '',
        project_id: calendar.project_id ?? NO_PROJECT,
    };
    editing.value = calendar.id;
}

const canSave = computed(() => {
    if (form.value.name.trim() === '') return false;
    if (editing.value === 'new' && form.value.source === 'ics') {
        return form.value.ics_url.trim() !== '';
    }
    return true;
});

async function save() {
    if (!canSave.value || busy.value) return;
    busy.value = true;
    try {
        const projectId = form.value.project_id === NO_PROJECT ? null : form.value.project_id;
        const project = props.projects.find((p) => p.id === projectId);
        let result: PlanCalendar | undefined;
        if (editing.value === 'new') {
            const body: PlanCalendarBody = {
                name: form.value.name.trim(),
                color: form.value.color,
                source: form.value.source,
            };
            if (form.value.source === 'ics') {
                body.ics_url = form.value.ics_url.trim();
            }
            if (projectId) {
                body.project_id = projectId;
                body.billable = project?.is_billable ?? false;
            }
            result = await props.createCalendar(body);
        } else if (editedCalendar.value) {
            const body: PlanCalendarBody = {
                name: form.value.name.trim(),
                color: form.value.color,
            };
            if (projectId !== editedCalendar.value.project_id) {
                body.project_id = projectId;
                body.billable = project?.is_billable ?? false;
            }
            if (form.value.ics_url.trim() !== '') {
                body.ics_url = form.value.ics_url.trim();
            }
            result = await props.updateCalendar(editedCalendar.value.id, body);
        }
        if (result) {
            editing.value = null;
        }
    } finally {
        busy.value = false;
    }
}

async function toggleVisible(calendar: PlanCalendar) {
    await props.updateCalendar(calendar.id, { is_visible: !calendar.is_visible });
}

async function sync(calendar: PlanCalendar) {
    syncing.value = calendar.id;
    try {
        await props.syncCalendar(calendar.id);
    } finally {
        syncing.value = null;
    }
}

async function remove(calendar: PlanCalendar) {
    if (confirmDelete.value !== calendar.id) {
        confirmDelete.value = calendar.id;
        return;
    }
    confirmDelete.value = null;
    await props.deleteCalendar(calendar.id);
}

function syncedLabel(calendar: PlanCalendar): string {
    if (calendar.source !== 'ics') return 'Edited here';
    if (calendar.last_sync_status === 'error') {
        return calendar.last_sync_error ?? 'Last import failed';
    }
    if (!calendar.last_synced_at) return 'Not imported yet';
    return `Read-only · imported ${getLocalizedDayJs(calendar.last_synced_at).fromNow()}`;
}
</script>

<template>
    <Popover v-model:open="open">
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
            <template v-if="editing === null">
                <div class="text-sm font-medium text-text-primary">Plan calendars</div>
                <div class="text-xs text-muted-foreground pb-3">
                    Only you can see your plan and your calendars.
                </div>
                <div v-if="calendars.length === 0" class="text-sm text-muted-foreground pb-3">
                    No calendars yet. A first calendar is created when you add a plan item.
                </div>
                <ul class="space-y-2 max-h-[50vh] overflow-y-auto">
                    <li
                        v-for="calendar in calendars"
                        :key="calendar.id"
                        class="flex items-start gap-2"
                        data-testid="plan_calendar_row">
                        <button
                            type="button"
                            class="mt-0.5 shrink-0"
                            :title="calendar.is_visible ? 'Hide' : 'Show'"
                            @click="toggleVisible(calendar)">
                            <span
                                class="flex h-4 w-4 items-center justify-center rounded-full"
                                :style="{
                                    backgroundColor: calendar.is_visible
                                        ? calendar.color
                                        : 'transparent',
                                    border: '2px solid ' + calendar.color,
                                }"></span>
                        </button>
                        <div class="min-w-0 flex-1">
                            <div
                                class="text-sm text-text-primary truncate"
                                :class="{ 'opacity-50': !calendar.is_visible }">
                                {{ calendar.name }}
                            </div>
                            <div
                                class="text-xs flex items-start gap-1"
                                :class="
                                    calendar.last_sync_status === 'error'
                                        ? 'text-red-500'
                                        : 'text-muted-foreground'
                                ">
                                <ExclamationTriangleIcon
                                    v-if="calendar.last_sync_status === 'error'"
                                    class="h-3.5 w-3.5 shrink-0 mt-px" />
                                <span class="break-words">{{ syncedLabel(calendar) }}</span>
                            </div>
                        </div>
                        <div class="flex items-center gap-0.5 shrink-0 text-icon-default">
                            <button
                                type="button"
                                class="p-1 hover:text-text-primary"
                                :title="calendar.is_visible ? 'Hide' : 'Show'"
                                @click="toggleVisible(calendar)">
                                <EyeIcon v-if="calendar.is_visible" class="h-4 w-4" />
                                <EyeSlashIcon v-else class="h-4 w-4" />
                            </button>
                            <button
                                v-if="calendar.source === 'ics'"
                                type="button"
                                class="p-1 hover:text-text-primary"
                                title="Import now"
                                :disabled="syncing === calendar.id"
                                @click="sync(calendar)">
                                <ArrowPathIcon
                                    class="h-4 w-4"
                                    :class="{ 'animate-spin': syncing === calendar.id }" />
                            </button>
                            <button
                                type="button"
                                class="p-1 hover:text-text-primary"
                                title="Edit"
                                @click="startEdit(calendar)">
                                <PencilIcon class="h-4 w-4" />
                            </button>
                            <button
                                type="button"
                                class="p-1 hover:text-destructive"
                                :class="{ 'text-destructive': confirmDelete === calendar.id }"
                                :title="
                                    confirmDelete === calendar.id
                                        ? 'Click again to delete the calendar and its plan items'
                                        : 'Delete'
                                "
                                @click="remove(calendar)"
                                @blur="confirmDelete = null">
                                <TrashIcon class="h-4 w-4" />
                            </button>
                        </div>
                    </li>
                </ul>
                <div v-if="confirmDelete" class="text-xs text-destructive pt-2">
                    Click the bin again to delete the calendar with all of its plan items. Tracked
                    time is kept.
                </div>
                <div class="flex flex-wrap gap-2 pt-4">
                    <Button
                        variant="outline"
                        size="sm"
                        type="button"
                        data-testid="plan_calendar_add_ics"
                        @click="startCreate('ics')">
                        <PlusIcon class="h-4 w-4" />
                        Import calendar (iCal)
                    </Button>
                    <Button
                        variant="outline"
                        size="sm"
                        type="button"
                        data-testid="plan_calendar_add_local"
                        @click="startCreate('local')">
                        <PlusIcon class="h-4 w-4" />
                        New calendar
                    </Button>
                </div>
            </template>

            <form v-else class="space-y-3" @submit.prevent="save">
                <div class="text-sm font-medium text-text-primary">
                    <template v-if="editing === 'new'">
                        {{ form.source === 'ics' ? 'Import a calendar' : 'New calendar' }}
                    </template>
                    <template v-else>Edit calendar</template>
                </div>
                <Field>
                    <FieldLabel>Name</FieldLabel>
                    <TextInput
                        v-model="form.name"
                        type="text"
                        class="block w-full"
                        data-testid="plan_calendar_name"
                        :placeholder="form.source === 'ics' ? 'Work (Zoho)' : 'Personal'" />
                </Field>
                <Field v-if="form.source === 'ics'">
                    <FieldLabel>
                        {{ editing === 'new' ? 'iCal address' : 'New iCal address (optional)' }}
                    </FieldLabel>
                    <TextInput
                        v-model="form.ics_url"
                        type="url"
                        class="block w-full"
                        data-testid="plan_calendar_url"
                        placeholder="https://…/basic.ics" />
                    <div class="text-xs text-muted-foreground">
                        The private iCal address of the calendar (in Google Calendar: Settings → the
                        calendar → “Secret address in iCal format”; in Zoho Calendar: the private
                        iCal URL in the sharing settings). It is stored encrypted and not shown
                        again. The events are read-only here.
                    </div>
                </Field>
                <Field>
                    <FieldLabel>Color</FieldLabel>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="color in COLORS"
                            :key="color"
                            type="button"
                            class="h-6 w-6 rounded-full border-2"
                            :style="{
                                backgroundColor: color,
                                borderColor:
                                    form.color === color ? 'var(--foreground)' : 'transparent',
                            }"
                            :aria-label="'Color ' + color"
                            @click="form.color = color"></button>
                    </div>
                </Field>
                <Field>
                    <FieldLabel>Default project for tracking</FieldLabel>
                    <Select v-model="form.project_id">
                        <SelectTrigger>
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem :value="NO_PROJECT">No project</SelectItem>
                            <SelectItem
                                v-for="project in activeProjects"
                                :key="project.id"
                                :value="project.id">
                                {{ project.name }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <div class="text-xs text-muted-foreground">
                        Items of this calendar are tracked on this project unless an item says
                        otherwise.
                    </div>
                </Field>
                <div class="flex justify-end gap-2 pt-1">
                    <Button variant="outline" size="sm" type="button" @click="editing = null">
                        Cancel
                    </Button>
                    <Button
                        size="sm"
                        type="submit"
                        :disabled="!canSave || busy"
                        data-testid="plan_calendar_save">
                        {{ busy ? 'Saving…' : editing === 'new' ? 'Add' : 'Save' }}
                    </Button>
                </div>
            </form>
        </PopoverContent>
    </Popover>
</template>
