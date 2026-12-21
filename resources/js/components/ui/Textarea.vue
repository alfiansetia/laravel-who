<script setup>
import { cn } from '@/lib/utils';

defineProps({
    class: { type: String, default: '' },
    readonly: { type: Boolean, default: false },
});

const model = defineModel();
</script>

<template>
    <textarea
        v-model="model"
        :readonly="readonly"
        :class="cn('flex min-h-20 w-full rounded-md border border-input bg-background px-3 py-2 text-base shadow-sm transition-colors placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50 md:text-sm', $props.class)"
    />
</template>
