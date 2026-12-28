<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import {
    ArrowTopRightOnSquareIcon,
    LinkIcon,
    LinkSlashIcon,
    PlayIcon,
    TagIcon,
    TrashIcon,
    VideoCameraIcon,
} from '@heroicons/vue/20/solid';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import TextareaInput from '@/packages/ui/src/Input/TextareaInput.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import { Button } from '@/packages/ui/src/Buttons';
import TimeTrackerProjectTaskDropdown from '@/packages/ui/src/TimeTracker/TimeTrackerProjectTaskDropdown.vue';
import TagDropdown from '@/packages/ui/src/Tag/TagDropdown.vue';
import BillableIcon from '@/packages/ui/src/Icons/BillableIcon.vue';
import TimeRangeFields from '@/packages/ui/src/TimeEntry/TimeRangeFields.vue';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../..';
import { Field, FieldLabel } from '../../field';
import { useBillableRatesLock } from '@/packages/ui/src/utils/useBillableRatesLock';
import {
    formatHumanReadableDuration,
    getDayJsInstance,
    getLocalizedDayJs,
} from '@/packages/ui/src/utils/time';
import type {
    Client,
    CreateClientBody,
    CreateProjectBody,
    Project,
    Tag,
    Task,
    TimeEntry,
} from '@/packages/api/src';
import type { PlanCalendar, PlanItem, PlanItemBody, PlanScope } from './planTypes';
import {
    buildRule,
    describeRepeat,
    emptyRepeatForm,
    parseRule,
    type RepeatEnd,
    type RepeatKind,
} from './planRecurrence';
import { toApiDate } from './usePlanInteractions';

const show = defineModel('show', { default: false });
const { locked: billableRatesLocked } = useBillableRatesLock();

const props = defineProps<{
    /** The item to edit, or null to create a new one */
    item: PlanItem | null;
    /** Start/end (UTC ISO) of a new item */
    start?: string;
    end?: string;
    calendars: PlanCalendar[];
    timeEntries: TimeEntry[];
    projects: Project[];
    tasks: Task[];
    clients: Client[];
    tags: Tag[];
    enableEstimatedTime: boolean;
    currency: string;
    canCreateProject: boolean;
    organizationBillableRate: number | null;
    createItem: (body: PlanItemBody) => Promise<PlanItem | undefined>;
    updateItem: (id: string, body: PlanItemBody) => Promise<PlanItem | undefined>;
    deleteItem: (id: string, scope?: PlanScope) => Promise<void>;
    trackItem: (id: string) => Promise<void>;
    linkTimeEntry: (planItemId: string, timeEntryId: string) => Promise<void>;
    unlinkTimeEntry: (planItemId: string, timeEntryId: string) => Promise<void>;
    createClient: (client: CreateClientBody) => Promise<Client | undefined>;
    createProject: (project: CreateProjectBody) => Promise<Project | undefined>;
    createTag: (name: string) => Promise<Tag | undefined>;
    formatTime: (iso: string) => string;
}>();

const titleInput = ref<{ focus: () => void } | null>(null);
const saving = ref(false);

const NO_REMINDER = 'none';
const reminderOptions = [
    { value: NO_REMINDER, label: 'No reminder' },
    { value: '0', label: 'At start' },
    { value: '5', label: '5 minutes before' },
    { value: '10', label: '10 minutes before' },
    { value: '15', label: '15 minutes before' },
    { value: '30', label: '30 minutes before' },
    { value: '60', label: '1 hour before' },
    { value: '1440', label: '1 day before' },
];

const form = ref({
    title: '',
    description: '',
    location: '',
    url: '',
    all_day: false,
    kind: 'event' as PlanItem['kind'],
    reminder: NO_REMINDER,
    calendar_id: null as string | null,
    project_id: null as string | null,
    task_id: null as string | null,
    tags: [] as string[],
    billable: false,
});
// Local (user timezone) ISO strings for the time fields, plain dates for all-day items
const localStart = ref(getLocalizedDayJs().format());
const localEnd = ref(getLocalizedDayJs().add(1, 'hour').format());
const startDate = ref('');
const endDate = ref('');
let categoryTouched = false;
let initializing = false;

// Recurrence
const repeat = ref(emptyRepeatForm());
const scope = ref<PlanScope>('this');
const isSeries = computed(() => !!props.item?.series_id);
const repeatKinds: RepeatKind[] = [
    'none',
    'daily',
    'weekdays',
    'weekly',
    'biweekly',
    'monthly',
    'yearly',
];
const repeatOptions = computed(() => {
    const start = form.value.all_day
        ? getDayJsInstance().utc(`${startDate.value || '2026-01-01'}T00:00:00Z`)
        : getLocalizedDayJs(localStart.value);
    const kinds =
        repeat.value.kind === 'custom' ? [...repeatKinds, 'custom' as RepeatKind] : repeatKinds;
    return kinds.map((kind) => ({
        value: kind,
        label: describeRepeat(kind, start.format('dddd'), start.date()),
    }));
});
const repeatEndOptions: { value: RepeatEnd; label: string }[] = [
    { value: 'never', label: 'No end' },
    { value: 'until', label: 'Until a date' },
    { value: 'count', label: 'A number of times' },
];
const currentRule = computed(() => buildRule(repeat.value));
const ruleChanged = computed(() => (currentRule.value ?? null) !== (props.item?.rrule ?? null));

const isExternal = computed(() => props.item?.is_external ?? false);
const isEditing = computed(() => props.item !== null);
const localCalendars = computed(() => props.calendars.filter((c) => c.source === 'local'));
const itemCalendar = computed(() =>
    props.calendars.find((c) => c.id === (props.item?.calendar_id ?? form.value.calendar_id))
);

function reset() {
    initializing = true;
    categoryTouched = false;
    scope.value = 'this';
    repeat.value = parseRule(props.item?.rrule ?? null);
    const item = props.item;
    if (item) {
        form.value = {
            title: item.title,
            description: item.description ?? '',
            location: item.location ?? '',
            url: item.url ?? '',
            all_day: item.all_day,
            kind: item.kind,
            reminder: item.reminders.length > 0 ? String(item.reminders[0]) : NO_REMINDER,
            calendar_id: item.calendar_id,
            project_id: item.project_id,
            task_id: item.task_id,
            tags: [...item.tags],
            billable: item.billable,
        };
        if (item.all_day) {
            startDate.value = item.start.slice(0, 10);
            // The stored end is exclusive, the form shows the last day
            endDate.value = getDayJsInstance()
                .utc(item.end)
                .subtract(1, 'day')
                .format('YYYY-MM-DD');
            localStart.value = getLocalizedDayJs().startOf('hour').format();
            localEnd.value = getLocalizedDayJs().startOf('hour').add(1, 'hour').format();
        } else {
            localStart.value = getLocalizedDayJs(item.start).format();
            localEnd.value = getLocalizedDayJs(item.end).format();
            startDate.value = getLocalizedDayJs(item.start).format('YYYY-MM-DD');
            endDate.value = startDate.value;
        }
    } else {
        const defaultCalendar = localCalendars.value[0];
        form.value = {
            title: '',
            description: '',
            location: '',
            url: '',
            all_day: false,
            kind: 'event',
            reminder: NO_REMINDER,
            calendar_id: defaultCalendar?.id ?? null,
            project_id: defaultCalendar?.project_id ?? null,
            task_id: defaultCalendar?.task_id ?? null,
            tags: [...(defaultCalendar?.tags ?? [])],
            billable: defaultCalendar?.billable ?? false,
        };
        const start = props.start
            ? getLocalizedDayJs(props.start)
            : getLocalizedDayJs().startOf('hour').add(1, 'hour');
        const end = props.end ? getLocalizedDayJs(props.end) : start.add(1, 'hour');
        localStart.value = start.format();
        localEnd.value = end.format();
        startDate.value = start.format('YYYY-MM-DD');
        endDate.value = startDate.value;
    }
    nextTick(() => {
        initializing = false;
    });
}

// Fork: on a phone the time of a new item is dragged on the calendar while the dialog (a sheet) is open
watch(
    () => [props.start, props.end],
    () => {
        if (!show.value || isEditing.value || !props.start) return;
        const start = getLocalizedDayJs(props.start);
        const end = props.end ? getLocalizedDayJs(props.end) : start.add(1, 'hour');
        localStart.value = start.format();
        localEnd.value = end.format();
        startDate.value = start.format('YYYY-MM-DD');
        endDate.value = startDate.value;
    }
);

watch(show, (value) => {
    if (value) {
        reset();
        nextTick(() => {
            if (!isExternal.value) {
                titleInput.value?.focus();
            }
        });
    }
});

watch(
    () => [form.value.project_id, form.value.task_id, form.value.tags, form.value.billable],
    () => {
        if (!initializing) {
            categoryTouched = true;
        }
    },
    { deep: true }
);

// A new project brings its own billable default, like in the time entry dialog
watch(
    () => form.value.project_id,
    (value) => {
        if (initializing || !value) return;
        const project = props.projects.find((p) => p.id === value);
        if (project) {
            form.value.billable = project.is_billable;
        }
    }
);

// A new item takes the default tracking category of the calendar it is put into
watch(
    () => form.value.calendar_id,
    (value) => {
        if (initializing || isEditing.value || categoryTouched) return;
        const calendar = props.calendars.find((c) => c.id === value);
        if (!calendar) return;
        initializing = true;
        form.value.project_id = calendar.project_id;
        form.value.task_id = calendar.task_id;
        form.value.tags = [...calendar.tags];
        form.value.billable = calendar.billable;
        nextTick(() => {
            initializing = false;
        });
    }
);

watch(startDate, (value) => {
    if (endDate.value < value) {
        endDate.value = value;
    }
});

const billableProxy = computed({
    get: () => (form.value.billable ? 'true' : 'false'),
    set: (value: string) => {
        form.value.billable = value === 'true';
    },
});

const linkedTimeEntries = computed(() => {
    const ids = new Set(props.item?.time_entry_ids ?? []);
    return props.timeEntries
        .filter((entry) => ids.has(entry.id))
        .sort((a, b) => a.start.localeCompare(b.start));
});

/** Linked time entries that are outside the loaded date range */
const linkedOutsideCount = computed(
    () => (props.item?.time_entry_ids.length ?? 0) - linkedTimeEntries.value.length
);

/** Time entries of the days around the item that could be "what I tracked for it" */
const linkCandidates = computed(() => {
    const item = props.item;
    if (!item) return [];
    const ids = new Set(item.time_entry_ids);
    const from = getDayJsInstance()(item.start).subtract(2, 'day');
    const to = getDayJsInstance()(item.end).add(2, 'day');
    return props.timeEntries
        .filter((entry) => {
            if (ids.has(entry.id) || entry.end === null || entry.type === 'break') return false;
            const start = getDayJsInstance()(entry.start);
            return start.isAfter(from) && start.isBefore(to);
        })
        .sort((a, b) => a.start.localeCompare(b.start));
});
const linkSelection = ref('');

function describeTimeEntry(entry: TimeEntry): string {
    const day = getLocalizedDayJs(entry.start).format('ddd D MMM');
    const range = entry.end
        ? `${props.formatTime(entry.start)} – ${props.formatTime(entry.end)}`
        : `${props.formatTime(entry.start)} – running`;
    const seconds = entry.end
        ? getDayJsInstance()(entry.end).diff(getDayJsInstance()(entry.start), 'second')
        : 0;
    const duration = entry.end ? ` · ${formatHumanReadableDuration(seconds)}` : '';
    return `${day}, ${range}${duration}`;
}

function buildBody(): PlanItemBody {
    const category: PlanItemBody = {
        project_id: form.value.project_id,
        task_id: form.value.project_id ? form.value.task_id : null,
        tags: form.value.tags,
        billable: form.value.billable,
    };
    const reminders = form.value.reminder === NO_REMINDER ? [] : [parseInt(form.value.reminder)];
    if (isExternal.value) {
        // Imported items: only the tracking category and the reminder are ours to change
        return categoryTouched ? { ...category, reminders } : { reminders };
    }
    if (repeat.value.end === 'until' && !repeat.value.until) {
        repeat.value.until = form.value.all_day
            ? startDate.value
            : getLocalizedDayJs(localStart.value).add(1, 'month').format('YYYY-MM-DD');
    }
    const body: PlanItemBody = {
        title: form.value.title.trim(),
        description: form.value.description.trim() || null,
        location: form.value.location.trim() || null,
        url: form.value.url.trim() || null,
        all_day: form.value.all_day,
        kind: form.value.kind,
        reminders,
    };
    if (form.value.calendar_id) {
        body.calendar_id = form.value.calendar_id;
    }
    if (form.value.all_day) {
        body.start = `${startDate.value}T00:00:00Z`;
        body.end = getDayJsInstance()
            .utc(`${endDate.value}T00:00:00Z`)
            .add(1, 'day')
            .format('YYYY-MM-DDTHH:mm:ss[Z]');
    } else {
        body.start = toApiDate(localStart.value);
        body.end = toApiDate(localEnd.value);
    }
    // Without a change the item keeps following the default category of its calendar
    if (categoryTouched) {
        Object.assign(body, category);
    }
    if (ruleChanged.value) {
        body.rrule = currentRule.value;
    }
    if (isSeries.value && scope.value !== 'this') {
        body.scope = scope.value;
    }
    return body;
}

const canSubmit = computed(() => {
    if (isExternal.value) return true;
    if (form.value.title.trim() === '') return false;
    if (form.value.all_day) return startDate.value !== '' && endDate.value >= startDate.value;
    return getLocalizedDayJs(localEnd.value).isAfter(getLocalizedDayJs(localStart.value));
});

async function submit() {
    if (!canSubmit.value || saving.value) return;
    saving.value = true;
    try {
        const body = buildBody();
        const result = props.item
            ? await props.updateItem(props.item.id, body)
            : await props.createItem(body);
        if (result) {
            show.value = false;
        }
    } finally {
        saving.value = false;
    }
}

async function remove() {
    if (!props.item) return;
    await props.deleteItem(props.item.id, isSeries.value ? scope.value : undefined);
    show.value = false;
}

async function track() {
    if (!props.item) return;
    saving.value = true;
    try {
        await props.trackItem(props.item.id);
        show.value = false;
    } finally {
        saving.value = false;
    }
}

async function link() {
    if (!props.item || !linkSelection.value) return;
    await props.linkTimeEntry(props.item.id, linkSelection.value);
    linkSelection.value = '';
}
</script>

<template>
    <DialogModal closeable :show="show" @close="show = false" @submit="submit">
        <template #title>
            <div class="flex items-center gap-2" data-testid="plan_item_modal_title">
                <span
                    class="inline-block w-3 h-3 rounded-full shrink-0"
                    :style="{ backgroundColor: itemCalendar?.color ?? '#3b82f6' }"></span>
                <span v-if="!isEditing">New plan item</span>
                <span v-else-if="isExternal">{{ item?.title }}</span>
                <span v-else>Edit plan item</span>
            </div>
        </template>

        <template #content>
            <!-- Imported from an external calendar: shown, not edited -->
            <div v-if="isExternal && item" class="space-y-2" data-testid="plan_item_external">
                <div class="text-text-primary font-medium">
                    <template v-if="item.all_day">
                        {{ startDate
                        }}<template v-if="endDate !== startDate"> – {{ endDate }}</template>
                        · all day
                    </template>
                    <template v-else>
                        {{ getLocalizedDayJs(item.start).format('ddd D MMM') }},
                        {{ formatTime(item.start) }} – {{ formatTime(item.end) }}
                    </template>
                </div>
                <div v-if="item.location" class="break-words">{{ item.location }}</div>
                <div
                    v-if="item.description"
                    class="whitespace-pre-line break-words max-h-40 overflow-y-auto">
                    {{ item.description }}
                </div>
                <div class="text-xs text-muted-foreground">
                    From the calendar “{{ itemCalendar?.name ?? 'external' }}”. Time and text are
                    changed in that calendar; the tracking category and reminder below are kept
                    here.
                </div>
            </div>

            <template v-else>
                <TextInput
                    id="plan_item_title"
                    ref="titleInput"
                    v-model="form.title"
                    aria-label="Title"
                    placeholder="What is planned?"
                    type="text"
                    class="block w-full"
                    data-testid="plan_item_title"
                    @keydown.enter="submit" />

                <div class="flex flex-wrap items-center gap-x-4 gap-y-2 pt-4">
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input
                            v-model="form.all_day"
                            type="checkbox"
                            class="rounded border-input-border"
                            data-testid="plan_item_all_day" />
                        <span>All day</span>
                    </label>
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input
                            type="checkbox"
                            class="rounded border-input-border"
                            :checked="form.kind === 'reminder'"
                            @change="
                                form.kind = ($event.target as HTMLInputElement).checked
                                    ? 'reminder'
                                    : 'event'
                            " />
                        <span>Reminder for myself</span>
                    </label>
                </div>

                <div v-if="form.all_day" class="grid grid-cols-2 gap-4 pt-4">
                    <Field>
                        <FieldLabel>First day</FieldLabel>
                        <input
                            v-model="startDate"
                            type="date"
                            class="h-9 w-full rounded-md border border-input-border bg-input-background px-3 text-sm text-text-primary" />
                    </Field>
                    <Field>
                        <FieldLabel>Last day</FieldLabel>
                        <input
                            v-model="endDate"
                            type="date"
                            :min="startDate"
                            class="h-9 w-full rounded-md border border-input-border bg-input-background px-3 text-sm text-text-primary" />
                    </Field>
                </div>
                <TimeRangeFields
                    v-else
                    v-model:start="localStart"
                    v-model:end="localEnd"
                    class="pt-4"></TimeRangeFields>

                <div
                    class="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-4"
                    data-testid="plan_item_repeat">
                    <Field>
                        <FieldLabel>Repeat</FieldLabel>
                        <Select v-model="repeat.kind">
                            <SelectTrigger data-testid="plan_item_repeat_kind">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="option in repeatOptions"
                                    :key="option.value"
                                    :value="option.value">
                                    {{ option.label }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </Field>
                    <Field v-if="repeat.kind !== 'none' && repeat.kind !== 'custom'">
                        <FieldLabel>Ends</FieldLabel>
                        <div class="flex items-center gap-2">
                            <Select v-model="repeat.end">
                                <SelectTrigger>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem
                                        v-for="option in repeatEndOptions"
                                        :key="option.value"
                                        :value="option.value">
                                        {{ option.label }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <input
                                v-if="repeat.end === 'until'"
                                v-model="repeat.until"
                                type="date"
                                class="h-9 min-w-0 flex-1 rounded-md border border-input-border bg-input-background px-2 text-sm text-text-primary" />
                            <input
                                v-if="repeat.end === 'count'"
                                v-model.number="repeat.count"
                                type="number"
                                min="1"
                                max="730"
                                class="h-9 w-20 rounded-md border border-input-border bg-input-background px-2 text-sm text-text-primary" />
                        </div>
                    </Field>
                    <div
                        v-if="repeat.kind === 'custom'"
                        class="text-xs text-muted-foreground self-end pb-2 break-all">
                        {{ repeat.custom }}
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-4">
                    <Field>
                        <FieldLabel>Location</FieldLabel>
                        <TextInput v-model="form.location" type="text" class="block w-full" />
                    </Field>
                    <Field>
                        <FieldLabel>Link</FieldLabel>
                        <TextInput
                            v-model="form.url"
                            type="url"
                            placeholder="https://"
                            class="block w-full" />
                    </Field>
                </div>
                <Field class="pt-4">
                    <FieldLabel>Notes</FieldLabel>
                    <TextareaInput v-model="form.description" :rows="2" class="block w-full" />
                </Field>
            </template>

            <div v-if="item?.meeting_url || item?.url" class="flex flex-wrap gap-2 pt-3">
                <a
                    v-if="item?.meeting_url"
                    :href="item.meeting_url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center gap-1.5 text-text-primary underline">
                    <VideoCameraIcon class="h-4 w-4" />
                    Join online meeting
                </a>
                <a
                    v-if="item?.url && item.url !== item.meeting_url"
                    :href="item.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center gap-1.5 text-text-primary underline">
                    <ArrowTopRightOnSquareIcon class="h-4 w-4" />
                    Open link
                </a>
            </div>

            <!-- Tracking category: what "Track this" copies into the time entry -->
            <div class="pt-4">
                <div class="text-xs font-medium text-muted-foreground pb-1">
                    Tracking category (used when this is tracked)
                </div>
                <div class="flex flex-col sm:flex-row sm:items-end gap-2">
                    <div class="flex-1 min-w-0">
                        <TimeTrackerProjectTaskDropdown
                            v-model:project="form.project_id"
                            v-model:task="form.task_id"
                            variant="input"
                            size="default"
                            :clients
                            :create-project
                            :create-client
                            :can-create-project
                            :currency
                            :organization-billable-rate="organizationBillableRate"
                            :projects="projects"
                            :tasks="tasks"
                            :enable-estimated-time="enableEstimatedTime" />
                    </div>
                    <div class="flex items-center gap-2 shrink-0">
                        <TagDropdown
                            v-model="form.tags"
                            :create-tag
                            :tags="tags"
                            :show-no-tag-option="false">
                            <template #trigger>
                                <Button variant="input">
                                    <TagIcon class="h-4 text-icon-default" />
                                    <span>{{
                                        form.tags.length === 0
                                            ? 'Tags'
                                            : `${form.tags.length} Tag${form.tags.length > 1 ? 's' : ''}`
                                    }}</span>
                                </Button>
                            </template>
                        </TagDropdown>
                        <Select v-model="billableProxy">
                            <SelectTrigger :show-chevron="false">
                                <SelectValue class="flex items-center gap-2">
                                    <BillableIcon class="h-4 text-icon-default" />
                                    <span>{{ form.billable ? 'Billable' : 'Non-Billable' }}</span>
                                </SelectValue>
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="true" :disabled="billableRatesLocked"
                                    >Billable</SelectItem
                                >
                                <SelectItem value="false">Non Billable</SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-4">
                <Field v-if="!isExternal && localCalendars.length > 0">
                    <FieldLabel>Calendar</FieldLabel>
                    <Select
                        :model-value="form.calendar_id ?? undefined"
                        @update:model-value="(v) => (form.calendar_id = String(v))">
                        <SelectTrigger>
                            <SelectValue placeholder="Calendar" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="calendar in localCalendars"
                                :key="calendar.id"
                                :value="calendar.id">
                                <span class="inline-flex items-center gap-2">
                                    <span
                                        class="inline-block w-2.5 h-2.5 rounded-full"
                                        :style="{ backgroundColor: calendar.color }"></span>
                                    {{ calendar.name }}
                                </span>
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </Field>
                <Field>
                    <FieldLabel>Reminder</FieldLabel>
                    <Select v-model="form.reminder">
                        <SelectTrigger>
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="option in reminderOptions"
                                :key="option.value"
                                :value="option.value">
                                {{ option.label }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </Field>
            </div>

            <div v-if="isSeries && !isExternal" class="pt-4" data-testid="plan_item_scope">
                <div class="text-xs font-medium text-muted-foreground pb-1">
                    This item repeats. Save or delete:
                </div>
                <div class="flex flex-wrap gap-x-4 gap-y-1">
                    <label
                        v-for="option in [
                            { value: 'this', label: 'Only this one' },
                            { value: 'following', label: 'This and the following' },
                            { value: 'all', label: 'All' },
                        ]"
                        :key="option.value"
                        class="flex items-center gap-2 cursor-pointer">
                        <input
                            v-model="scope"
                            type="radio"
                            name="plan_item_scope"
                            :value="option.value"
                            :data-testid="'plan_item_scope_' + option.value" />
                        <span>{{ option.label }}</span>
                    </label>
                </div>
                <div v-if="ruleChanged" class="text-xs text-muted-foreground pt-1">
                    The changed repetition applies from this one on; later ones are replaced (those
                    with tracked time are kept as single items).
                </div>
            </div>

            <!-- Plan → Tracked -->
            <div v-if="item" class="pt-5" data-testid="plan_item_tracked_section">
                <div class="text-xs font-medium text-muted-foreground pb-1">Tracked for this</div>
                <div
                    v-if="linkedTimeEntries.length === 0 && linkedOutsideCount === 0"
                    class="text-muted-foreground">
                    Nothing tracked yet. A plan item does not count as time on its own.
                </div>
                <ul v-else class="space-y-1">
                    <li
                        v-for="entry in linkedTimeEntries"
                        :key="entry.id"
                        class="flex items-center justify-between gap-2 rounded-md border border-border px-2 py-1"
                        data-testid="plan_item_linked_entry">
                        <span class="min-w-0 truncate">
                            <LinkIcon class="inline h-3.5 w-3.5 mr-1 text-icon-default" />
                            {{ describeTimeEntry(entry) }}
                            <span v-if="entry.description" class="text-muted-foreground">
                                · {{ entry.description }}</span
                            >
                        </span>
                        <button
                            type="button"
                            class="shrink-0 inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-text-primary"
                            title="Remove the connection. The time entry stays."
                            @click="unlinkTimeEntry(item.id, entry.id)">
                            <LinkSlashIcon class="h-3.5 w-3.5" />
                            Unlink
                        </button>
                    </li>
                    <li v-if="linkedOutsideCount > 0" class="text-muted-foreground text-xs">
                        + {{ linkedOutsideCount }} more outside the dates shown
                    </li>
                </ul>
                <div class="flex flex-wrap items-center gap-2 pt-2">
                    <Button
                        v-if="!item.all_day"
                        variant="outline"
                        size="sm"
                        type="button"
                        :disabled="saving"
                        data-testid="plan_item_modal_track"
                        @click="track">
                        <PlayIcon class="h-3.5 w-3.5" />
                        Track this ({{ formatTime(item.start) }} – {{ formatTime(item.end) }})
                    </Button>
                    <template v-if="linkCandidates.length > 0">
                        <Select v-model="linkSelection">
                            <SelectTrigger class="h-8 max-w-[16rem]">
                                <SelectValue placeholder="Link an existing time entry…" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="entry in linkCandidates"
                                    :key="entry.id"
                                    :value="entry.id">
                                    {{ describeTimeEntry(entry) }}
                                    <template v-if="entry.description">
                                        · {{ entry.description }}</template
                                    >
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <Button
                            variant="outline"
                            size="sm"
                            type="button"
                            :disabled="!linkSelection"
                            @click="link">
                            Link
                        </Button>
                    </template>
                </div>
            </div>
        </template>

        <template #footer>
            <button
                v-if="item && !isExternal"
                type="button"
                class="me-auto inline-flex items-center gap-1.5 text-sm text-destructive hover:underline"
                data-testid="plan_item_delete"
                @click="remove">
                <TrashIcon class="h-4 w-4" />
                Delete
            </button>
            <SecondaryButton tabindex="2" @click="show = false">Cancel</SecondaryButton>
            <PrimaryButton
                tabindex="2"
                class="ms-3"
                :class="{ 'opacity-25': saving || !canSubmit }"
                :disabled="saving || !canSubmit"
                data-testid="plan_item_submit"
                @click="submit">
                {{ isEditing ? 'Save' : 'Add to plan' }}
            </PrimaryButton>
        </template>
    </DialogModal>
</template>
