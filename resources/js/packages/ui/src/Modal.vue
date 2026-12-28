<script setup lang="ts">
import { Dialog, DialogContent, DialogFooter } from './dialog/index';
import { computed, inject, nextTick, provide } from 'vue';
// Fork: calendar dialogs become a bottom sheet on phones
import CalendarBottomSheet from './FullCalendar/mobile/CalendarBottomSheet.vue';
import { CALENDAR_SHEET_KEY } from './FullCalendar/mobile/calendarSheet';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    maxWidth: {
        type: String,
        default: '2xl',
    },
    closeable: {
        type: Boolean,
        default: true,
    },
    // Fork: the sheet shows a Save button only for dialogs that can be submitted
    submittable: {
        type: Boolean,
        default: false,
    },
});

const sheet = inject(CALENDAR_SHEET_KEY, null);
// Dialogs opened from inside this one (e.g. "create project") stay normal dialogs
provide(CALENDAR_SHEET_KEY, null);
const asSheet = computed(() => sheet?.active.value === true);

const emit = defineEmits(['close', 'submit']);

const close = () => {
    if (props.closeable) {
        emit('close');
    }
};

// Ctrl+Enter (Cmd+Enter on macOS) submits the modal from any focused element inside it.
// Handled in the capture phase so child elements (buttons, dropdown triggers, inputs with
// their own Enter handlers) never see the keystroke and cannot open or double-submit.
async function onKeydownCapture(event: KeyboardEvent) {
    if (event.key !== 'Enter' || !(event.ctrlKey || event.metaKey) || event.isComposing) {
        return;
    }
    event.preventDefault();
    event.stopPropagation();
    // Inputs like the time and duration fields commit their value on blur, so blur first
    // and let the resulting model updates settle before submitting.
    const active = document.activeElement;
    if (active instanceof HTMLElement) {
        active.blur();
    }
    await nextTick();
    emit('submit');
}

const maxWidthClass = computed(() => {
    return {
        sm: 'sm:max-w-sm',
        md: 'sm:max-w-md',
        lg: 'sm:max-w-lg',
        xl: 'sm:max-w-xl',
        '2xl': 'sm:max-w-2xl',
    }[props.maxWidth];
});
</script>

<template>
    <CalendarBottomSheet
        v-if="asSheet && sheet"
        v-model:minimized="sheet.minimized.value"
        v-model:peek-height="sheet.peekHeight.value"
        :show="show"
        :summary="sheet.summary.value"
        :submittable="submittable"
        @close="close"
        @submit="emit('submit')">
        <div class="min-w-0" @keydown.capture="onKeydownCapture">
            <slot />
        </div>
        <slot name="footer" />
    </CalendarBottomSheet>
    <Dialog v-else :open="show" @update:open="close">
        <DialogContent :class="maxWidthClass">
            <div class="min-w-0" @keydown.capture="onKeydownCapture">
                <slot />
            </div>

            <DialogFooter>
                <slot name="footer" />
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
