<script setup lang="ts">
import { getCurrentInstance } from 'vue';
import Modal from './Modal.vue';

const emit = defineEmits(['close', 'submit']);

defineProps({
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
});

// Fork: whether the parent listens to submit, so the phone sheet knows whether to offer a Save button
const submittable = !!getCurrentInstance()?.vnode.props?.onSubmit;

const close = () => {
    emit('close');
};
</script>

<template>
    <Modal
        :show="show"
        :max-width="maxWidth"
        :closeable="closeable"
        :submittable="submittable"
        @close="close"
        @submit="emit('submit')">
        <div class="px-4 lg:px-6 py-4">
            <div class="text-lg font-medium text-text-primary" role="heading">
                <slot name="title" />
            </div>

            <div class="mt-4 text-sm text-text-secondary">
                <slot name="content" />
            </div>
        </div>

        <div
            class="flex flex-row justify-end px-6 py-4 border-t border-card-background-separator bg-default-background rounded-b-2xl text-end">
            <slot name="footer" />
        </div>
    </Modal>
</template>
