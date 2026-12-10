<script setup>
import AppLayout from '@/components/AppLayout.vue';
import KarganUnitForm from './partials/KarganUnitForm.vue';

defineProps({
    title: { type: String, default: 'Buat Kargan Unit' },
    products: { type: Array, default: () => [] },
    vendors: { type: Array, default: () => [] },
});
</script>

<template>
    <AppLayout>
        <KarganUnitForm :title="title" mode="create" :products="products" :vendors="vendors" />
    </AppLayout>
</template>
