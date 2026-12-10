<script setup>
import AppLayout from '@/components/AppLayout.vue';
import KarganUnitForm from './partials/KarganUnitForm.vue';

defineProps({
    title: { type: String, default: 'Edit Kargan Unit' },
    record: { type: Object, default: null },
    products: { type: Array, default: () => [] },
    vendors: { type: Array, default: () => [] },
});
</script>

<template>
    <AppLayout>
        <KarganUnitForm :title="title" mode="edit" :record="record" :products="products" :vendors="vendors" />
    </AppLayout>
</template>
