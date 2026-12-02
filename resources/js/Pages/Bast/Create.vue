<script setup>
import AppLayout from '@/components/AppLayout.vue';
import BastForm from './partials/BastForm.vue';

defineProps({
    title: { type: String, default: 'Create BAST' },
    products: { type: Array, default: () => [] },
    nextNo: { type: [Number, String], default: '' },
});
</script>

<template>
    <AppLayout>
        <BastForm :title="title" mode="create" :products="products" :next-no="nextNo" />
    </AppLayout>
</template>
