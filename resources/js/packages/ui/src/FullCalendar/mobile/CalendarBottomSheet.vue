<script setup lang="ts">
/**
 * Fork: the dialogs of the calendar on a phone. Opens at 90% of the screen; the chevron (or a swipe down on the
 * header or on the form at its top) collapses it to its header so that the calendar is usable again, e.g. to drag the time of a new item.
 */
import { nextTick, onUnmounted, ref, watch } from 'vue';
import { ChevronDownIcon, ChevronUpIcon, XMarkIcon } from '@heroicons/vue/20/solid';

const props = defineProps<{
    show: boolean;
    summary: { label: string; time: string } | null;
    submittable: boolean;
}>();

const minimized = defineModel<boolean>('minimized', { default: false });
const peekHeight = defineModel<number>('peekHeight', { default: 0 });

const emit = defineEmits<{
    close: [];
    submit: [];
}>();

const sheetRef = ref<HTMLElement | null>(null);
const headerRef = ref<HTMLElement | null>(null);
const dragOffset = ref(0);
const dragging = ref(false);

let headerObserver: ResizeObserver | null = null;
let openedAt = 0;

/** The tap that opened the sheet ends with a click on the backdrop, which must not collapse it again */
function onBackdropClick() {
    if (Date.now() - openedAt < 500) return;
    minimized.value = true;
}

watch(
    () => props.show,
    (value) => {
        if (value) {
            openedAt = Date.now();
            minimized.value = false;
            document.addEventListener('keydown', onKeydown);
            // The forms focus their first field when they open; on a phone that pops the keyboard up over the
            // sheet before the user has decided to type
            setTimeout(() => {
                const active = document.activeElement;
                if (active instanceof HTMLElement && sheetRef.value?.contains(active)) {
                    active.blur();
                }
            }, 60);
            nextTick(() => {
                if (!headerRef.value) return;
                headerObserver?.disconnect();
                headerObserver = new ResizeObserver(() => {
                    peekHeight.value = headerRef.value?.offsetHeight ?? 0;
                });
                headerObserver.observe(headerRef.value);
                peekHeight.value = headerRef.value.offsetHeight;
            });
        } else {
            document.removeEventListener('keydown', onKeydown);
            headerObserver?.disconnect();
            headerObserver = null;
        }
    },
    { immediate: true }
);

onUnmounted(() => {
    document.removeEventListener('keydown', onKeydown);
    headerObserver?.disconnect();
});

function onKeydown(e: KeyboardEvent) {
    if (e.key === 'Escape' && !e.defaultPrevented) {
        // A dropdown inside the sheet closes itself first
        const open = document.querySelector('[data-reka-popper-content-wrapper]');
        if (open) return;
        emit('close');
    }
}

async function submit() {
    const active = document.activeElement;
    if (active instanceof HTMLElement) {
        active.blur();
    }
    await nextTick();
    emit('submit');
}

// --- dragging the sheet up/down ------------------------------------------------
// From anywhere on the header (the chevron and the buttons included: a drag there does not click them), and
// down from the form when it is scrolled to its top, like a native bottom sheet.
let startY = 0;
let startTime = 0;
let pointerId: number | null = null;
let moved = false;

function beginDrag(y: number) {
    startY = y;
    startTime = Date.now();
    moved = false;
    dragging.value = true;
    dragOffset.value = 0;
}

function moveDrag(y: number) {
    const dy = y - startY;
    if (Math.abs(dy) >= 6) moved = true;
    // An expanded sheet does not go further up, a collapsed one does not go further down
    dragOffset.value = minimized.value ? Math.min(0, dy) : Math.max(0, dy);
}

/** Returns whether the gesture was a drag (not a tap) */
function endDrag(y: number): boolean {
    const dy = y - startY;
    const fast = Math.abs(dy) / Math.max(1, Date.now() - startTime) > 0.5;
    dragging.value = false;
    dragOffset.value = 0;
    if (!moved) return false;
    if (!minimized.value && (dy > 80 || (fast && dy > 20))) {
        minimized.value = true;
    } else if (minimized.value && (dy < -60 || (fast && dy < -20))) {
        minimized.value = false;
    }
    return true;
}

function swallowNextClick() {
    const swallow = (ev: Event) => {
        ev.stopPropagation();
        ev.preventDefault();
    };
    window.addEventListener('click', swallow, { capture: true, once: true });
    setTimeout(() => window.removeEventListener('click', swallow, { capture: true }), 400);
}

function onHeaderPointerDown(e: PointerEvent) {
    if (e.pointerType === 'mouse' && e.button !== 0) return;
    pointerId = e.pointerId;
    beginDrag(e.clientY);
}

function onHeaderPointerMove(e: PointerEvent) {
    if (!dragging.value || e.pointerId !== pointerId) return;
    if (!moved && Math.abs(e.clientY - startY) >= 6) {
        // Only now: a capture at pointerdown would take the click away from the buttons
        (e.currentTarget as HTMLElement).setPointerCapture(e.pointerId);
    }
    moveDrag(e.clientY);
}

function onHeaderPointerUp(e: PointerEvent) {
    if (!dragging.value || e.pointerId !== pointerId) return;
    pointerId = null;
    const onButton = !!(e.target as HTMLElement).closest('button');
    if (endDrag(e.clientY)) {
        swallowNextClick();
    } else if (!onButton && minimized.value) {
        // A tap on the header of a collapsed sheet opens it
        minimized.value = false;
    }
}

function onHeaderPointerCancel() {
    dragging.value = false;
    dragOffset.value = 0;
    pointerId = null;
}

// The form: a pull down while it is at its top drags the sheet instead of scrolling
const bodyRef = ref<HTMLElement | null>(null);
let bodyTouch: { id: number; y: number; active: boolean } | null = null;

function onBodyTouchStart(e: TouchEvent) {
    if (e.touches.length !== 1 || minimized.value) {
        bodyTouch = null;
        return;
    }
    bodyTouch = { id: e.touches[0]!.identifier, y: e.touches[0]!.clientY, active: false };
}

function onBodyTouchMove(e: TouchEvent) {
    if (!bodyTouch) return;
    const t = Array.from(e.touches).find((x) => x.identifier === bodyTouch!.id);
    if (!t) return;
    if (!bodyTouch.active) {
        const dy = t.clientY - bodyTouch.y;
        if (Math.abs(dy) < 6) return;
        if (dy < 0 || (bodyRef.value?.scrollTop ?? 0) > 0) {
            bodyTouch = null;
            return;
        }
        bodyTouch.active = true;
        beginDrag(bodyTouch.y);
        (document.activeElement as HTMLElement | null)?.blur?.();
    }
    e.preventDefault();
    moveDrag(t.clientY);
}

function onBodyTouchEnd(e: TouchEvent) {
    if (!bodyTouch) return;
    const current = bodyTouch;
    bodyTouch = null;
    if (!current.active) return;
    const t = Array.from(e.changedTouches).find((x) => x.identifier === current.id);
    if (endDrag(t ? t.clientY : startY)) swallowNextClick();
}

watch(bodyRef, (el, old) => {
    old?.removeEventListener('touchstart', onBodyTouchStart);
    old?.removeEventListener('touchmove', onBodyTouchMove);
    old?.removeEventListener('touchend', onBodyTouchEnd);
    old?.removeEventListener('touchcancel', onBodyTouchEnd);
    el?.addEventListener('touchstart', onBodyTouchStart, { passive: true });
    el?.addEventListener('touchmove', onBodyTouchMove, { passive: false });
    el?.addEventListener('touchend', onBodyTouchEnd);
    el?.addEventListener('touchcancel', onBodyTouchEnd);
});
</script>

<template>
    <Teleport to="body">
        <Transition
            enter-active-class="transition-opacity duration-200"
            enter-from-class="opacity-0"
            leave-active-class="transition-opacity duration-200"
            leave-to-class="opacity-0">
            <div
                v-if="show && !minimized"
                class="fixed inset-0 z-50 bg-black/30"
                data-testid="calendar_sheet_backdrop"
                @click="onBackdropClick"></div>
        </Transition>
        <Transition
            enter-active-class="transition-transform duration-300 ease-out"
            enter-from-class="translate-y-full"
            leave-active-class="transition-transform duration-200 ease-in"
            leave-to-class="translate-y-full">
            <div v-if="show" class="pointer-events-none fixed inset-x-0 bottom-0 z-50">
                <div
                    ref="sheetRef"
                    role="dialog"
                    aria-modal="false"
                    class="fc-sheet pointer-events-auto flex flex-col h-[90dvh] rounded-t-2xl border-t border-border-tertiary bg-default-background shadow-[0_-8px_30px_rgba(0,0,0,0.35)]"
                    :class="{ 'fc-sheet-animate': !dragging }"
                    :style="{
                        transform: minimized
                            ? `translateY(calc(100% - ${peekHeight}px + ${dragOffset}px))`
                            : `translateY(${dragOffset}px)`,
                    }"
                    :data-minimized="minimized"
                    data-testid="calendar_sheet">
                    <div
                        ref="headerRef"
                        class="shrink-0 touch-none select-none"
                        data-testid="calendar_sheet_header"
                        @pointerdown="onHeaderPointerDown"
                        @pointermove="onHeaderPointerMove"
                        @pointerup="onHeaderPointerUp"
                        @pointercancel="onHeaderPointerCancel">
                        <div class="flex justify-center pt-1">
                            <button
                                type="button"
                                class="flex h-6 w-14 items-center justify-center rounded-full text-muted-foreground"
                                :aria-label="minimized ? 'Expand' : 'Minimize'"
                                data-testid="calendar_sheet_toggle"
                                @click="minimized = !minimized">
                                <ChevronUpIcon v-if="minimized" class="h-6 w-6" />
                                <ChevronDownIcon v-else class="h-6 w-6" />
                            </button>
                        </div>
                        <div class="flex items-center justify-between gap-3 px-3 pb-2">
                            <button
                                type="button"
                                class="flex h-10 w-10 items-center justify-center rounded-full text-text-primary hover:bg-secondary"
                                aria-label="Close"
                                data-testid="calendar_sheet_close"
                                @click="emit('close')">
                                <XMarkIcon class="h-6 w-6" />
                            </button>
                            <div
                                v-if="summary"
                                class="min-w-0 flex-1"
                                data-testid="calendar_sheet_summary">
                                <div class="truncate text-xs text-muted-foreground">
                                    {{ summary.label }}
                                </div>
                                <div
                                    class="truncate text-base font-medium text-text-primary tabular-nums">
                                    {{ summary.time }}
                                </div>
                            </div>
                            <button
                                v-if="submittable"
                                type="button"
                                class="h-10 rounded-full bg-[#8ab4f8] px-6 text-sm font-semibold text-[#062e6f]"
                                data-testid="calendar_sheet_save"
                                @click="submit">
                                Save
                            </button>
                            <span v-else class="w-10"></span>
                        </div>
                    </div>
                    <div
                        ref="bodyRef"
                        class="min-h-0 flex-1 overflow-y-auto overscroll-contain border-t border-border pb-[env(safe-area-inset-bottom)]"
                        :inert="minimized || undefined">
                        <slot />
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>

<style scoped>
.fc-sheet-animate {
    transition: transform 250ms cubic-bezier(0.2, 0, 0, 1);
}
</style>
