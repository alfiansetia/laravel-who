<script setup>
import { computed, ref } from 'vue';
import { ChevronDown, CircleAlert, CopyPlus, ListTree, Printer, RefreshCw } from '@lucide/vue';
import Button from '@/components/ui/Button.vue';
import Card from '@/components/ui/Card.vue';
import EmptyState from '@/components/EmptyState.vue';
import { formatBerat, formatDate } from '@/lib/format';
import { expiredClass, expiredState, formatMasa } from './aparStatus';

// Grouping APAR per area: satu kartu per area (bisa di-collapse), badge
// berisi total/expired/segera expired, baris APAR di dalamnya.
// Props: rows (record terfilter, sudah urut area lalu jadwal dari API),
//        loading (boolean), error (string).
// Emit: edit (row), duplicate (row), retry.
const props = defineProps({
    rows: { type: Array, default: () => [] },
    loading: { type: Boolean, default: false },
    error: { type: String, default: '' },
});

const emit = defineEmits(['edit', 'duplicate', 'retry']);

const groups = computed(() => {
    const map = new Map();
    for (const row of props.rows) {
        const key = String(row.area ?? '');
        if (!map.has(key)) {
            map.set(key, { area: key, rows: [], expired: 0, soon: 0 });
        }
        const group = map.get(key);
        group.rows.push(row);
        const state = expiredState(row.expired);
        if (state === 'expired') {
            group.expired += 1;
        } else if (state === 'soon') {
            group.soon += 1;
        }
    }
    return [...map.values()];
});

const collapsed = ref(new Set());

function toggleArea(area) {
    const next = new Set(collapsed.value);
    if (next.has(area)) {
        next.delete(area);
    } else {
        next.add(area);
    }
    collapsed.value = next;
}
</script>

<template>
    <div>
        <p v-if="rows.length" class="mb-3 text-xs text-muted-foreground">
            {{ rows.length }} APAR &middot; {{ groups.length }} area
        </p>

        <div v-if="loading && rows.length === 0" class="space-y-3" aria-busy="true">
            <div v-for="i in 3" :key="i" class="h-28 animate-pulse rounded-lg border bg-slate-100" />
        </div>

        <Card v-else-if="error && rows.length === 0" class="p-3">
            <EmptyState
                :icon="CircleAlert"
                title="Grouping gagal dimuat"
                :message="error"
            >
                <template #action>
                    <Button variant="outline" size="sm" @click="emit('retry')"><RefreshCw /> Coba Lagi</Button>
                </template>
            </EmptyState>
        </Card>

        <Card v-else-if="rows.length === 0" class="p-3">
            <EmptyState
                :icon="ListTree"
                title="Data APAR tidak ditemukan"
                message="Ubah kata kunci pencarian atau tambah data baru."
            />
        </Card>

        <div v-else class="space-y-3">
            <Card v-for="group in groups" :key="group.area">
                <button
                    type="button"
                    class="flex w-full flex-wrap items-center gap-x-2 gap-y-1 px-3 py-2.5 text-left hover:bg-accent focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring"
                    :aria-expanded="!collapsed.has(group.area)"
                    :aria-label="`${collapsed.has(group.area) ? 'Buka' : 'Tutup'} area ${group.area || '-'}`"
                    @click="toggleArea(group.area)"
                >
                    <ChevronDown
                        class="size-4 shrink-0 transition-transform"
                        :class="collapsed.has(group.area) ? '-rotate-90' : ''"
                    />
                    <span class="min-w-0 flex-1 truncate font-semibold">{{ group.area || '-' }}</span>
                    <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium tabular-nums text-slate-600">{{ group.rows.length }} APAR</span>
                    <span v-if="group.expired" class="rounded-full bg-red-100 px-2 py-0.5 text-[11px] font-medium tabular-nums text-red-700">{{ group.expired }} Expired</span>
                    <span v-if="group.soon" class="rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-medium tabular-nums text-amber-700">{{ group.soon }} Expired &lt; 3 Bulan</span>
                </button>
                <div v-if="!collapsed.has(group.area)" class="divide-y border-t">
                    <div
                        v-for="row in group.rows"
                        :key="row.id"
                        class="flex cursor-pointer flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2 text-sm hover:bg-accent/60"
                        title="Klik untuk edit"
                        @click="emit('edit', row)"
                    >
                        <span><span class="text-muted-foreground">Jadwal</span> {{ formatDate(row.jadwal) }}</span>
                        <span :class="expiredClass(row.expired)"><span class="font-normal text-muted-foreground">Expired</span> {{ formatDate(row.expired) }}</span>
                        <span><span class="text-muted-foreground">Masa</span> {{ formatMasa(row.masa) }}</span>
                        <span><span class="text-muted-foreground">Isi</span> {{ formatBerat(row.isi) }}</span>
                        <span><span class="text-muted-foreground">Jenis</span> {{ row.jenis || '-' }}</span>
                        <span class="min-w-40 flex-1 break-words">{{ row.desc || '-' }}</span>
                        <span class="ml-auto flex shrink-0 gap-1" @click.stop>
                            <Button variant="ghost" size="sm" as="a" title="Cetak form pemeriksaan" :href="`/apars/${row.id}/print`" target="_blank" rel="noopener"><Printer /></Button>
                            <Button variant="ghost" size="sm" title="Duplikasi" @click.stop="emit('duplicate', row)"><CopyPlus /></Button>
                        </span>
                    </div>
                </div>
            </Card>
        </div>

        <p v-if="error && rows.length > 0" class="mt-2 text-xs text-destructive">
            {{ error }}
            <button type="button" class="font-medium underline" @click="emit('retry')">Coba lagi</button>
        </p>
    </div>
</template>
