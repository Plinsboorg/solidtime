<script setup lang="ts">
import { computed } from 'vue';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '..';
import { Field, FieldDescription, FieldLabel } from '../field';
import { GlobeAltIcon } from '@heroicons/vue/20/solid';

// Fork: three levels. "Team & management" is upstream's non-public project (members of the project plus managers,
// admins and the owner); "Private" is the fork's private project (only the user it belongs to).
const isPublic = defineModel<boolean>({ default: false });
const isPrivate = defineModel<boolean>('private', { default: false });

const visibility = computed({
    get: () => (isPrivate.value ? 'private' : isPublic.value ? 'public' : 'team'),
    set: (value: string) => {
        isPublic.value = value === 'public';
        isPrivate.value = value === 'private';
    },
});

const description = computed(() => {
    if (visibility.value === 'private') {
        return 'Only you can see this project, its tasks and its time entries. Nobody else, whatever their role.';
    }
    if (visibility.value === 'public') {
        return 'This project is visible to all members of the organization.';
    }
    return 'This project is visible to its project members and to the managers, admins and owner of the organization.';
});
</script>

<template>
    <Field>
        <FieldLabel :icon="GlobeAltIcon" for="visibility">Visibility</FieldLabel>
        <Select v-model="visibility">
            <SelectTrigger id="visibility">
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value="public">Public</SelectItem>
                <SelectItem value="team">Team &amp; management</SelectItem>
                <SelectItem value="private">Private</SelectItem>
            </SelectContent>
        </Select>
        <FieldDescription>{{ description }}</FieldDescription>
    </Field>
</template>

<style scoped></style>
