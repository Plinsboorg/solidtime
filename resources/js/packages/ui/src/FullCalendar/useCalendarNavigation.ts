import { computed, ref } from 'vue';
import type { Dayjs } from 'dayjs';
import { getLocalizedDayJs } from '../utils/time';
import { getWeekStartDayNumber } from '../utils/settings';
import { getDateRangeLabel } from '../utils/dateRange';

export function useCalendarNavigation(callbacks: {
    onDatesChange: (payload: { start: Dayjs; end: Dayjs }) => void;
    scrollToCurrentTime: () => void;
    initialDate?: Dayjs | null;
}) {
    const activeView = ref('timeGridWeek');
    const currentDate = ref(callbacks.initialDate ?? getLocalizedDayJs());

    function getFirstDay(): number {
        return getWeekStartDayNumber();
    }

    const viewDays = computed<Dayjs[]>(() => {
        // Fork: the month view shows whole weeks from the week of the 1st to the week of the last day
        if (activeView.value === 'dayGridMonth') {
            const firstDay = getFirstDay();
            const monthStart = currentDate.value.startOf('month');
            const gridStart = monthStart.subtract((monthStart.day() - firstDay + 7) % 7, 'day');
            const monthEnd = currentDate.value.endOf('month').startOf('day');
            const gridEnd = monthEnd.add((firstDay + 6 - monthEnd.day() + 7) % 7, 'day');
            const days: Dayjs[] = [];
            for (let d = gridStart; !d.isAfter(gridEnd); d = d.add(1, 'day')) {
                days.push(d);
            }
            return days;
        }

        const numDays = activeView.value === 'timeGridWeek' ? 7 : 1;

        if (numDays === 1) {
            // Fork: the phone layout has a three-day view that starts on the current day, like Google Calendar
            if (activeView.value === 'timeGrid3Day') {
                const first = currentDate.value.startOf('day');
                return [first, first.add(1, 'day'), first.add(2, 'day')];
            }
            return [currentDate.value.startOf('day')];
        }

        const firstDay = getFirstDay();
        const today = currentDate.value.startOf('day');
        const offset = (today.day() - firstDay + 7) % 7;
        const weekStart = today.subtract(offset, 'day');

        const days: Dayjs[] = [];
        for (let i = 0; i < numDays; i++) {
            days.push(weekStart.add(i, 'day'));
        }
        return days;
    });

    const rangeLabel = computed(() => {
        const days = viewDays.value;
        if (days.length === 0) return '';
        if (activeView.value === 'dayGridMonth') return currentDate.value.format('MMMM YYYY');
        return getDateRangeLabel(days[0]!, days[days.length - 1]!);
    });

    function emitDatesChange() {
        const days = viewDays.value;
        if (days.length === 0) return;

        const start = days[0]!;
        const end = days[days.length - 1]!.add(1, 'day');
        callbacks.onDatesChange({ start, end });
    }

    function stepDays(): number {
        if (activeView.value === 'timeGridWeek') return 7;
        if (activeView.value === 'timeGrid3Day') return 3;
        return 1;
    }

    function handlePrev() {
        currentDate.value =
            activeView.value === 'dayGridMonth'
                ? currentDate.value.subtract(1, 'month')
                : currentDate.value.subtract(stepDays(), 'day');
        emitDatesChange();
        callbacks.scrollToCurrentTime();
    }

    function handleNext() {
        currentDate.value =
            activeView.value === 'dayGridMonth'
                ? currentDate.value.add(1, 'month')
                : currentDate.value.add(stepDays(), 'day');
        emitDatesChange();
        callbacks.scrollToCurrentTime();
    }

    function handleToday() {
        currentDate.value = getLocalizedDayJs();
        emitDatesChange();
        callbacks.scrollToCurrentTime();
    }

    /** Fork: jump to a date picked on the phone layout */
    function goToDate(date: Dayjs) {
        currentDate.value = date.startOf('day');
        emitDatesChange();
    }

    function handleChangeView(view: string) {
        activeView.value = view;
        emitDatesChange();
        callbacks.scrollToCurrentTime();
    }

    return {
        activeView,
        currentDate,
        viewDays,
        rangeLabel,
        emitDatesChange,
        handlePrev,
        handleNext,
        handleToday,
        handleChangeView,
        goToDate,
    };
}
