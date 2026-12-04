import { computed, type Ref } from 'vue';
import { useQuery, useQueryClient } from '@tanstack/vue-query';
import type { Dayjs } from 'dayjs';
import { api } from '@/packages/api/src';
import type {
    PlanActions,
    PlanCalendar,
    PlanCalendarBody,
    PlanItem,
    PlanItemBody,
    PlanScope,
    PlanTrackBody,
} from '@/packages/ui/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useNotificationsStore } from '@/utils/notification';
import { getExpandedCalendarDateRange } from '@/utils/useTimeEntriesCalendarQuery';
import { requestPlanReminderPermission } from '@/utils/usePlanReminders';

/**
 * Data layer of the Plan column (fork feature).
 * The plan endpoints are not part of the generated API client, they are called through its axios instance
 * (same base URL, same authentication).
 */
function base(): string {
    return `/v1/organizations/${getCurrentOrganizationId()}`;
}

function toApiDate(value: string): string {
    return value.replace(/\.\d+Z$/, 'Z').replace(/\+00:00$/, 'Z');
}

export function usePlanCalendarsQuery() {
    return useQuery<PlanCalendar[]>({
        queryKey: computed(() => ['plan', 'calendars', getCurrentOrganizationId()]),
        enabled: computed(() => !!getCurrentOrganizationId()),
        queryFn: async () => {
            const response = await api.axios.get<{ data: PlanCalendar[] }>(
                `${base()}/plan-calendars`
            );
            return response.data.data;
        },
        staleTime: 1000 * 30,
    });
}

export function usePlanItemsQuery(
    calendarStart: Ref<Dayjs | undefined>,
    calendarEnd: Ref<Dayjs | undefined>
) {
    const range = computed(() => {
        if (!calendarStart.value || !calendarEnd.value) {
            return { start: null, end: null };
        }
        // Same range as the time entries of the calendar: one period before and after for smooth navigation
        return getExpandedCalendarDateRange(calendarStart.value, calendarEnd.value);
    });

    return useQuery<PlanItem[]>({
        queryKey: computed(() => [
            'plan',
            'items',
            {
                start: range.value.start,
                end: range.value.end,
                organization: getCurrentOrganizationId(),
            },
        ]),
        enabled: computed(
            () => !!getCurrentOrganizationId() && !!range.value.start && !!range.value.end
        ),
        placeholderData: (previousData) => previousData,
        queryFn: async () => {
            const response = await api.axios.get<{ data: PlanItem[] }>(`${base()}/plan-items`, {
                params: {
                    start: toApiDate(range.value.start!),
                    end: toApiDate(range.value.end!),
                },
            });
            return response.data.data;
        },
        staleTime: 1000 * 30,
        // Imported calendars change in the background
        refetchInterval: 1000 * 60 * 5,
    });
}

export function usePlanActions(): PlanActions {
    const queryClient = useQueryClient();
    const { handleApiRequestNotifications } = useNotificationsStore();

    function refreshPlan() {
        queryClient.invalidateQueries({ queryKey: ['plan'] });
    }

    function refreshTimeEntries() {
        queryClient.invalidateQueries({ queryKey: ['timeEntries'] });
        queryClient.invalidateQueries({ queryKey: ['goals'] });
    }

    return {
        async createItem(body: PlanItemBody) {
            if (body.reminders && body.reminders.length > 0) {
                requestPlanReminderPermission();
            }
            const response = await handleApiRequestNotifications(
                () => api.axios.post<{ data: PlanItem }>(`${base()}/plan-items`, body),
                undefined,
                'Failed to add the plan item'
            );
            refreshPlan();
            return response?.data.data;
        },
        async updateItem(id: string, body: PlanItemBody) {
            if (body.reminders && body.reminders.length > 0) {
                requestPlanReminderPermission();
            }
            const response = await handleApiRequestNotifications(
                () => api.axios.put<{ data: PlanItem }>(`${base()}/plan-items/${id}`, body),
                undefined,
                'Failed to update the plan item'
            );
            refreshPlan();
            return response?.data.data;
        },
        async deleteItem(id: string, scope?: PlanScope) {
            await handleApiRequestNotifications(
                () =>
                    api.axios.delete(`${base()}/plan-items/${id}`, {
                        params: scope && scope !== 'this' ? { scope } : undefined,
                    }),
                'Plan item deleted',
                'Failed to delete the plan item'
            );
            refreshPlan();
        },
        async trackItem(id: string, body?: PlanTrackBody) {
            await handleApiRequestNotifications(
                () => api.axios.post(`${base()}/plan-items/${id}/track`, body ?? {}),
                'Tracked: time entry created',
                'Failed to track the plan item'
            );
            refreshPlan();
            refreshTimeEntries();
        },
        async linkTimeEntry(planItemId: string, timeEntryId: string) {
            await handleApiRequestNotifications(
                () =>
                    api.axios.post(`${base()}/plan-items/${planItemId}/time-entries`, {
                        time_entry_id: timeEntryId,
                    }),
                'Time entry linked to the plan item',
                'Failed to link the time entry'
            );
            refreshPlan();
        },
        async unlinkTimeEntry(planItemId: string, timeEntryId: string) {
            await handleApiRequestNotifications(
                () =>
                    api.axios.delete(
                        `${base()}/plan-items/${planItemId}/time-entries/${timeEntryId}`
                    ),
                'Time entry unlinked',
                'Failed to unlink the time entry'
            );
            refreshPlan();
        },
        async createCalendar(body: PlanCalendarBody) {
            const response = await handleApiRequestNotifications(
                () => api.axios.post<{ data: PlanCalendar }>(`${base()}/plan-calendars`, body),
                body.source === 'ics' ? 'Calendar imported' : 'Calendar created',
                'Failed to add the calendar'
            );
            refreshPlan();
            return response?.data.data;
        },
        async updateCalendar(id: string, body: PlanCalendarBody) {
            const response = await handleApiRequestNotifications(
                () => api.axios.put<{ data: PlanCalendar }>(`${base()}/plan-calendars/${id}`, body),
                undefined,
                'Failed to update the calendar'
            );
            refreshPlan();
            return response?.data.data;
        },
        async deleteCalendar(id: string) {
            await handleApiRequestNotifications(
                () => api.axios.delete(`${base()}/plan-calendars/${id}`),
                'Calendar deleted',
                'Failed to delete the calendar'
            );
            refreshPlan();
        },
        async syncCalendar(id: string) {
            await handleApiRequestNotifications(
                () => api.axios.post(`${base()}/plan-calendars/${id}/sync`),
                'Calendar imported',
                'Failed to import the calendar'
            );
            refreshPlan();
        },
    };
}
