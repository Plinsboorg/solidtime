import { onMounted, onUnmounted } from 'vue';
import { useQuery } from '@tanstack/vue-query';
import { api } from '@/packages/api/src';
import type { PlanItem } from '@/packages/ui/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useNotificationsStore } from '@/utils/notification';
import { formatTime } from '@/packages/ui/src/utils/time';

const STORAGE_KEY = 'solidtime:plan-reminders-fired';
const CHECK_INTERVAL_MS = 20 * 1000;
// A reminder that became due while the app was closed is still shown for this long
const GRACE_MS = 10 * 60 * 1000;

function apiDate(date: Date): string {
    return date.toISOString().replace(/\.\d+Z$/, 'Z');
}

function loadFired(): Record<string, number> {
    try {
        return JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '{}') as Record<string, number>;
    } catch {
        return {};
    }
}

function saveFired(fired: Record<string, number>) {
    // Forget reminders of the past days
    const cutoff = Date.now() - 3 * 24 * 60 * 60 * 1000;
    for (const key of Object.keys(fired)) {
        if ((fired[key] ?? 0) < cutoff) {
            delete fired[key];
        }
    }
    try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(fired));
    } catch {
        // storage is full or blocked: the reminder may show again after a reload
    }
}

/**
 * Reminders of plan items (fork feature), while solidtime is open in a browser tab.
 * A due reminder is shown as a browser notification when the user allowed them, and always as a message in the app.
 * The permission is asked when a reminder is set (see requestPlanReminderPermission).
 */
export function usePlanReminders() {
    const { addNotification } = useNotificationsStore();
    let timer: ReturnType<typeof setInterval> | null = null;

    const { data } = useQuery<PlanItem[]>({
        queryKey: ['plan', 'reminders', getCurrentOrganizationId()],
        enabled: !!getCurrentOrganizationId(),
        queryFn: async () => {
            const now = new Date();
            // Reminders reach at most 28 days ahead of an item (see the API), most are minutes
            const response = await api.axios.get<{ data: PlanItem[] }>(
                `/v1/organizations/${getCurrentOrganizationId()}/plan-items`,
                {
                    params: {
                        start: apiDate(new Date(now.getTime() - GRACE_MS)),
                        end: apiDate(new Date(now.getTime() + 2 * 24 * 60 * 60 * 1000)),
                    },
                }
            );
            return response.data.data.filter((item) => item.reminders.length > 0);
        },
        refetchInterval: 5 * 60 * 1000,
        staleTime: 60 * 1000,
        retry: false,
    });

    function startOf(item: PlanItem): number {
        if (item.all_day) {
            // All-day items are dates: remind relative to the local midnight of the first day
            const [year, month, day] = item.start.slice(0, 10).split('-').map(Number);
            return new Date(year!, month! - 1, day!).getTime();
        }
        return new Date(item.start).getTime();
    }

    function check() {
        const items = data.value ?? [];
        if (items.length === 0) return;
        const now = Date.now();
        const fired = loadFired();
        let changed = false;
        for (const item of items) {
            const start = startOf(item);
            for (const minutes of item.reminders) {
                const due = start - minutes * 60 * 1000;
                const key = `${item.id}:${minutes}:${item.start}`;
                if (fired[key] || now < due || now > due + GRACE_MS) continue;
                fired[key] = now;
                changed = true;
                show(item, start - now);
            }
        }
        if (changed) {
            saveFired(fired);
        }
    }

    function show(item: PlanItem, msUntilStart: number) {
        const minutes = Math.round(msUntilStart / 60000);
        let when: string;
        if (item.all_day) {
            when = 'all day';
        } else if (minutes > 0) {
            when = `in ${minutes} min (${formatTime(item.start)})`;
        } else {
            when = `now (${formatTime(item.start)})`;
        }
        const body = [when, item.location].filter(Boolean).join(' · ');
        addNotification('success', item.title, body);
        if (typeof Notification !== 'undefined' && Notification.permission === 'granted') {
            try {
                const notification = new Notification(item.title, {
                    body,
                    tag: `plan-${item.id}`,
                });
                notification.onclick = () => {
                    window.focus();
                    if (item.meeting_url) {
                        window.open(item.meeting_url, '_blank', 'noopener');
                    }
                    notification.close();
                };
            } catch {
                // some browsers only allow notifications from a service worker
            }
        }
    }

    onMounted(() => {
        timer = setInterval(check, CHECK_INTERVAL_MS);
        setTimeout(check, 3000);
    });

    onUnmounted(() => {
        if (timer) {
            clearInterval(timer);
            timer = null;
        }
    });
}

/** Ask for the browser permission. Must be called from a user action (for example saving an item with a reminder). */
export function requestPlanReminderPermission() {
    if (typeof Notification !== 'undefined' && Notification.permission === 'default') {
        Notification.requestPermission().catch(() => undefined);
    }
}
