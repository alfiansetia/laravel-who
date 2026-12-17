<script setup>
import { computed } from 'vue';
import { CalendarDays, ChevronLeft, ChevronRight, CircleAlert, LayoutGrid, RefreshCw } from '@lucide/vue';
import Button from '@/components/ui/Button.vue';
import Card from '@/components/ui/Card.vue';
import EmptyState from '@/components/EmptyState.vue';
import { todayYmd } from '@/lib/format';

// Kalender tahunan PestControl, dua mode:
// - "day": grid 12 bulan berisi angka tanggal, hari berjadwal ditandai titik.
// - "month": kartu 12 bulan berisi nama bulan saja + badge jumlah data (hanya bila ada).
// Props: year (number), mode ("day"|"month"),
//        rows (record terfilter untuk tahun itu, `date` format Y-m-d),
//        loading (boolean), error (string).
// Emit: update:year (number), update:mode ("day"|"month"), retry,
//       select-day ({ date, label, rows }) — klik satu hari,
//       select-month ({ month, label, rows }) — klik bulan (month = indeks 0-11).
const props = defineProps({
    year: { type: Number, required: true },
    mode: { type: String, default: 'month' },
    rows: { type: Array, default: () => [] },
    loading: { type: Boolean, default: false },
    error: { type: String, default: '' },
});

const emit = defineEmits(['update:year', 'update:mode', 'retry', 'select-day', 'select-month']);

const MONTHS = [
    'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
    'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];
const DAYS = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];

const currentYear = new Date().getFullYear();
const today = todayYmd();
const pad = (n) => String(n).padStart(2, '0');

function ymd(y, m, d) {
    return `${y}-${pad(m)}-${pad(d)}`;
}

const byDate = computed(() => {
    const map = new Map();
    for (const row of props.rows) {
        const key = String(row.date ?? '').slice(0, 10);
        if (!key) {
            continue;
        }
        if (!map.has(key)) {
            map.set(key, []);
        }
        map.get(key).push(row);
    }
    return map;
});

const activeDays = computed(() => byDate.value.size);

const months = computed(() => MONTHS.map((name, m) => {
    const blanks = (new Date(props.year, m, 1).getDay() + 6) % 7;
    const dim = new Date(props.year, m + 1, 0).getDate();
    const cells = Array.from({ length: dim }, (_, i) => {
        const date = ymd(props.year, m + 1, i + 1);
        const rows = byDate.value.get(date) ?? [];
        return { d: i + 1, date, rows, count: rows.length, isToday: date === today };
    });
    return { index: m, name, blanks, cells, rows: cells.flatMap((c) => c.rows) };
}));

function selectDay(month, cell) {
    emit('select-day', {
        date: cell.date,
        label: `${cell.d} ${month.name} ${props.year}`,
        rows: cell.rows,
    });
}

function selectMonth(month) {
    emit('select-month', {
        month: month.index,
        label: `${month.name} ${props.year}`,
        rows: month.rows,
    });
}
</script>

<template>
    <div>
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-1">
                <Button variant="ghost" size="icon" aria-label="Tahun sebelumnya" @click="emit('update:year', year - 1)"><ChevronLeft /></Button>
                <span class="min-w-16 text-center text-lg font-semibold tabular-nums">{{ year }}</span>
                <Button variant="ghost" size="icon" aria-label="Tahun berikutnya" @click="emit('update:year', year + 1)"><ChevronRight /></Button>
                <Button v-if="year !== currentYear" variant="ghost" size="sm" @click="emit('update:year', currentYear)">Tahun ini</Button>
            </div>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                <p class="text-xs text-muted-foreground">{{ rows.length }} data &middot; {{ activeDays }} hari aktif</p>
                <span v-if="mode === 'day'" class="inline-flex items-center gap-1.5 text-xs text-muted-foreground"><span class="size-1.5 rounded-full bg-primary" aria-hidden="true" /> Ada jadwal — klik untuk detail</span>
                <span class="inline-flex items-center gap-1">
                    <Button :variant="mode === 'day' ? 'secondary' : 'outline'" size="sm" @click="emit('update:mode', 'day')"><CalendarDays /> Hari</Button>
                    <Button :variant="mode === 'month' ? 'secondary' : 'outline'" size="sm" @click="emit('update:mode', 'month')"><LayoutGrid /> Bulan</Button>
                </span>
            </div>
        </div>

        <div v-if="loading && rows.length === 0" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4" aria-busy="true">
            <div
                v-for="i in 12"
                :key="i"
                class="animate-pulse rounded-lg border bg-slate-100"
                :class="mode === 'month' ? 'h-20' : 'h-44'"
            />
        </div>

        <Card v-else-if="error && rows.length === 0" class="p-3">
            <EmptyState
                :icon="CircleAlert"
                title="Kalender gagal dimuat"
                :message="error"
            >
                <template #action>
                    <Button variant="outline" size="sm" @click="emit('retry')"><RefreshCw /> Coba Lagi</Button>
                </template>
            </EmptyState>
        </Card>

        <div v-else-if="mode === 'month'" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
            <Card v-for="month in months" :key="month.index">
                <button
                    type="button"
                    class="flex min-h-20 w-full items-center justify-between gap-2 rounded-lg px-4 py-3 text-left hover:bg-accent focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring"
                    :title="`Lihat semua jadwal ${month.name} ${year}`"
                    :aria-label="`Lihat semua jadwal ${month.name} ${year}${month.rows.length ? `, ${month.rows.length} jadwal` : ''}`"
                    @click="selectMonth(month)"
                >
                    <span class="font-semibold">{{ month.name }}</span>
                    <span
                        v-if="month.rows.length"
                        class="rounded-full bg-primary/10 px-2 py-0.5 text-[11px] font-medium tabular-nums text-primary"
                    >{{ month.rows.length }}</span>
                </button>
            </Card>
        </div>

        <div v-else class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
            <Card v-for="month in months" :key="month.index" class="p-3">
                <button
                    type="button"
                    class="mb-2 flex w-full items-center justify-between gap-2 rounded-md px-1 py-1 text-left hover:bg-accent focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring"
                    :title="`Lihat semua jadwal ${month.name} ${year}`"
                    :aria-label="`Lihat semua jadwal ${month.name} ${year}`"
                    @click="selectMonth(month)"
                >
                    <span class="font-semibold">{{ month.name }}</span>
                    <span
                        class="rounded-full px-2 py-0.5 text-[11px] font-medium tabular-nums"
                        :class="month.rows.length ? 'bg-primary/10 text-primary' : 'bg-slate-100 text-muted-foreground'"
                    >{{ month.rows.length }} jadwal</span>
                </button>
                <div class="mb-1 grid grid-cols-7 text-center text-[11px] font-medium text-muted-foreground">
                    <span v-for="d in DAYS" :key="d" class="py-0.5">{{ d }}</span>
                </div>
                <div class="grid grid-cols-7 gap-0.5">
                    <span v-for="b in month.blanks" :key="`blank-${month.index}-${b}`" aria-hidden="true" />
                    <button
                        v-for="cell in month.cells"
                        :key="cell.date"
                        type="button"
                        class="flex aspect-square flex-col items-center justify-center rounded-md text-xs transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring sm:text-sm"
                        :class="[
                            cell.count > 0
                                ? 'bg-primary/10 font-semibold text-primary hover:bg-primary/20'
                                : 'hover:bg-accent',
                            cell.isToday ? 'ring-1 ring-inset ring-primary' : '',
                        ]"
                        :aria-label="`${cell.d} ${month.name} ${year}${cell.count ? `, ${cell.count} jadwal` : ''}`"
                        :title="cell.count ? `${cell.count} jadwal — klik untuk detail` : 'Klik untuk detail'"
                        @click="selectDay(month, cell)"
                    >
                        <span class="leading-none">{{ cell.d }}</span>
                        <span v-if="cell.count" aria-hidden="true" class="mt-0.5 size-1 shrink-0 rounded-full bg-primary" />
                        <span v-else aria-hidden="true" class="mt-0.5 size-1 shrink-0" />
                    </button>
                </div>
            </Card>
        </div>

        <p v-if="error && rows.length > 0" class="mt-2 text-xs text-destructive">
            {{ error }}
            <button type="button" class="font-medium underline" @click="emit('retry')">Coba lagi</button>
        </p>
    </div>
</template>
