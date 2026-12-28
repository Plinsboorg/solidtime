/**
 * The few recurrence patterns the dialog offers, and their translation from and to RFC 5545 rules.
 * Rules that the dialog can not express (created through the API) are kept as they are ("custom").
 */
export type RepeatKind =
    'none' | 'daily' | 'weekdays' | 'weekly' | 'biweekly' | 'monthly' | 'yearly' | 'custom';

export type RepeatEnd = 'never' | 'until' | 'count';

export interface RepeatForm {
    kind: RepeatKind;
    end: RepeatEnd;
    /** YYYY-MM-DD, last day on which the item may occur */
    until: string;
    count: number;
    /** The original rule, used when kind is "custom" */
    custom: string;
}

const BASE_RULES: Record<Exclude<RepeatKind, 'none' | 'custom'>, string> = {
    daily: 'FREQ=DAILY',
    weekdays: 'FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR',
    weekly: 'FREQ=WEEKLY',
    biweekly: 'FREQ=WEEKLY;INTERVAL=2',
    monthly: 'FREQ=MONTHLY',
    yearly: 'FREQ=YEARLY',
};

export function emptyRepeatForm(): RepeatForm {
    return { kind: 'none', end: 'never', until: '', count: 10, custom: '' };
}

export function parseRule(rule: string | null): RepeatForm {
    const form = emptyRepeatForm();
    if (!rule) return form;
    const parts = rule
        .toUpperCase()
        .replace(/^RRULE:/, '')
        .split(';')
        .filter(Boolean);
    const rest: string[] = [];
    for (const part of parts) {
        const [key, value] = part.split('=');
        if (key === 'COUNT' && value) {
            form.end = 'count';
            form.count = parseInt(value) || 10;
        } else if (key === 'UNTIL' && value) {
            form.end = 'until';
            form.until = `${value.slice(0, 4)}-${value.slice(4, 6)}-${value.slice(6, 8)}`;
        } else {
            rest.push(part);
        }
    }
    const base = rest.join(';');
    const match = (Object.keys(BASE_RULES) as (keyof typeof BASE_RULES)[]).find(
        (kind) => BASE_RULES[kind] === base
    );
    if (match) {
        form.kind = match;
    } else {
        form.kind = 'custom';
        form.custom = rule;
    }
    return form;
}

export function buildRule(form: RepeatForm): string | null {
    if (form.kind === 'none') return null;
    if (form.kind === 'custom') return form.custom || null;
    let rule = BASE_RULES[form.kind];
    if (form.end === 'count' && form.count > 0) {
        rule += `;COUNT=${Math.min(Math.floor(form.count), 730)}`;
    } else if (form.end === 'until' && /^\d{4}-\d{2}-\d{2}$/.test(form.until)) {
        rule += `;UNTIL=${form.until.replace(/-/g, '')}T235959Z`;
    }
    return rule;
}

export function describeRepeat(kind: RepeatKind, weekday: string, dayOfMonth: number): string {
    switch (kind) {
        case 'none':
            return 'Does not repeat';
        case 'daily':
            return 'Every day';
        case 'weekdays':
            return 'Every weekday (Mon–Fri)';
        case 'weekly':
            return `Every week on ${weekday}`;
        case 'biweekly':
            return `Every 2 weeks on ${weekday}`;
        case 'monthly':
            return `Every month on day ${dayOfMonth}`;
        case 'yearly':
            return 'Every year';
        case 'custom':
            return 'Custom rule';
    }
}
