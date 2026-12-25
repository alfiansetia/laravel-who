<script setup>
import { computed, ref } from 'vue';
import { Copy, Download, RefreshCw } from '@lucide/vue';
import AppLayout from '@/components/AppLayout.vue';
import PageHeader from '@/components/PageHeader.vue';
import DataTable from '@/components/DataTable.vue';
import FormField from '@/components/FormField.vue';
import MultiSelect from '@/components/MultiSelect.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import TableToolbar from '@/components/TableToolbar.vue';
import Button from '@/components/ui/Button.vue';
import { useBlock } from '@/composables/useBlock';
import { useClientTable } from '@/composables/useClientTable';
import api from '@/lib/axios';
import { copyRows, downloadCsv } from '@/lib/export';
import { formatQtyID, truncate } from '@/lib/odoo';

const props = defineProps({
    title: { type: String, default: 'Lot Expired' },
    filters: { type: Object, default: () => ({}) },
});

const { withBlock } = useBlock();
const table = useClientTable((p) => api.get('/stock/lot-expired', { params: p }), { searchKeys: ['code', 'name', 'lot', 'location'] });

const locationOptions = [
    { label: 'CENTER', value: 'center' },
    { label: 'CIBUBUR', value: 'cbb' },
    { label: 'KARANTINA', value: 'krtn' },
    { label: 'BADSTOCK', value: 'badstock' },
    { label: 'DEMO', value: 'demo' },
];

function initialLocations() {
    const raw = props.filters.location;
    if (Array.isArray(raw) && raw.length > 0) {
        return raw.map(String);
    }
    if (typeof raw === 'string' && raw !== '') {
        return raw.split(',').map((s) => s.trim()).filter(Boolean);
    }
    return ['center'];
}

const locations = ref(initialLocations());
const bucket = ref('lt6');
// Periode dataset yang sudah dimuat: 'window' (ED ≤ 6 bulan) atau 'all'
// (semua yang punya ED). 'all' memuat ulang dari server hanya bila
// dataset saat ini masih jendela 6 bulan.
const fetchedPeriod = ref('window');
const searchBox = ref('');
const page = ref(1);

const bucketOptions = [
    { label: 'Semua ED', value: 'all' },
    { label: 'ED < 6 bulan', value: 'lt6' },
    { label: 'ED < 3 bulan', value: 'lt3' },
    { label: 'Expired bulan ini', value: 'this_month' },
    { label: 'Sudah expired', value: 'expired' },
];

function pad(n) {
    return String(n).padStart(2, '0');
}

function toYmd(d) {
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

function todayYmd() {
    return toYmd(new Date());
}

// Overflow sama seperti Carbon addMonths() di server (EdPendek).
function addMonthsYmd(ymd, months) {
    const d = new Date(`${ymd}T00:00:00`);
    d.setMonth(d.getMonth() + months);
    return toYmd(d);
}

function isExpired(row) {
    if (!row.expiry_date) {
        return false;
    }
    const expiry = String(row.expiry_date).slice(0, 10);
    const today = todayYmd();
    if (row.expiry_is_month_only) {
        return today.slice(0, 7) > expiry.slice(0, 7);
    }
    return expiry <= today;
}

function statusOf(row) {
    if (!row.expiry_date) {
        return { status: 'secondary', label: '-' };
    }
    const expiry = String(row.expiry_date).slice(0, 10);
    const today = todayYmd();
    if (isExpired(row)) {
        return { status: 'danger', label: 'Expired' };
    }
    if (expiry.slice(0, 7) === today.slice(0, 7)) {
        return { status: 'warning', label: 'Expired bulan ini' };
    }
    if (expiry <= addMonthsYmd(today, 3)) {
        return { status: 'warning', label: '< 3 bulan' };
    }
    if (expiry <= addMonthsYmd(today, 6)) {
        return { status: 'secondary', label: '< 6 bulan' };
    }
    return { status: 'secondary', label: '> 6 bulan' };
}

function matchBucket(row) {
    if (!row.expiry_date) {
        return false;
    }
    const expiry = String(row.expiry_date).slice(0, 10);
    const today = todayYmd();
    switch (bucket.value) {
        case 'expired':
            return isExpired(row);
        case 'this_month':
            return expiry.slice(0, 7) === today.slice(0, 7);
        case 'lt3':
            return expiry <= addMonthsYmd(today, 3);
        case 'lt6':
            return expiry <= addMonthsYmd(today, 6);
        default:
            return true;
    }
}

const filteredAll = computed(() => table.filtered.value.filter(matchBucket));

const pageRows = computed(() => {
    const start = (page.value - 1) * table.perPage.value;
    return filteredAll.value.slice(start, start + table.perPage.value);
});

const totalPagesFiltered = computed(() => Math.max(1, Math.ceil(filteredAll.value.length / table.perPage.value)));

const activeCount = computed(() => locations.value.length + (bucket.value !== 'lt6' ? 1 : 0));

function formatEd(row) {
    if (!row.expiry_date) {
        return '-';
    }
    return String(row.expiry_date).slice(0, row.expiry_is_month_only ? 7 : 10).replaceAll('-', '.');
}

function lotEdLabel(row) {
    const lot = row.lot || '-';
    return row.expiry_date ? `${lot}/${formatEd(row)}` : lot;
}

const exportCols = ['code', 'name', 'lot_ed', 'location', 'quantity'];

function exportRows() {
    return filteredAll.value.map((row) => ({ ...row, lot_ed: lotEdLabel(row) }));
}

function onCopy() {
    copyRows(exportRows(), exportCols, 'Lot Expired');
}

function onDownload() {
    downloadCsv('lot-expired.csv', exportRows(), exportCols);
}

const columns = [
    { key: 'code', label: 'Kode', mono: true },
    { key: 'name', label: 'Nama Produk' },
    { key: 'lot_ed', label: 'Lot/ED', mono: true },
    { key: 'location', label: 'Lokasi' },
    { key: 'quantity', label: 'Qty', align: 'right' },
    { key: 'status', label: 'Status', align: 'center' },
];

function locationParams() {
    return locations.value.length > 0 ? { location: locations.value } : {};
}

async function load() {
    page.value = 1;
    const period = bucket.value === 'all' ? 'all' : fetchedPeriod.value;
    await withBlock(() => table.fetch({ ...locationParams(), period }));
    fetchedPeriod.value = period;
}

function setBucket(v) {
    bucket.value = v;
    page.value = 1;
    if (v === 'all' && fetchedPeriod.value !== 'all') {
        load();
    }
}

function onSearch(value) {
    page.value = 1;
    table.setSearch(value);
}

function resetFilter() {
    locations.value = ['center'];
    bucket.value = 'lt6';
    fetchedPeriod.value = 'window';
    searchBox.value = '';
    table.setSearch('', 0);
    load();
}

load();
</script>

<template>
    <AppLayout>
        <PageHeader :title="props.title">
            <template #actions>
                <Button variant="outline" size="sm" :disabled="filteredAll.length === 0" @click="onCopy"><Copy /> Salin</Button>
                <Button variant="outline" size="sm" :disabled="filteredAll.length === 0" @click="onDownload"><Download /> CSV</Button>
            </template>
        </PageHeader>

        <TableToolbar v-model="searchBox" placeholder="Cari kode / nama / lot..." :active-count="activeCount" @search="onSearch" @reset="resetFilter">
            <Button variant="outline" size="sm" :disabled="table.loading.value" @click="load"><RefreshCw /> Segarkan</Button>
            <template #filters>
                <FormField label="Lokasi">
                    <MultiSelect v-model="locations" :options="locationOptions" placeholder="Pilih lokasi..." />
                </FormField>
                <FormField label="Periode ED">
                    <SearchableSelect :model-value="bucket" :options="bucketOptions" placeholder="ED < 6 bulan" :clearable="false" @update:model-value="setBucket" />
                </FormField>
            </template>
            <template #filterActions>
                <Button size="sm" @click="load">Terapkan</Button>
            </template>
        </TableToolbar>

        <DataTable
            :columns="columns"
            :rows="pageRows"
            :loading="table.loading.value"
            :error="table.error.value"
            :page="page"
            :total-pages="totalPagesFiltered"
            :total="filteredAll.length"
            :per-page="table.perPage.value"
            :per-page-options="[10, 25, 50, 100]"
            sortable
            row-key="key"
            empty-title="Tidak ada lot expired"
            empty-message="Ubah filter lokasi atau periode ED."
            @update:page="page = $event"
            @update:per-page="table.setPerPage(Number($event)); page = 1"
            @sort="table.toggleSort"
        >
            <template #cell-code="{ row }"><b>{{ row.code ?? '-' }}</b></template>
            <template #cell-name="{ row }"><span :title="row.name ?? ''">{{ truncate(row.name, 60) }}</span></template>
            <template #cell-lot_ed="{ row }">{{ lotEdLabel(row) }}</template>
            <template #cell-quantity="{ row }">{{ formatQtyID(row.quantity) }}</template>
            <template #cell-status="{ row }">
                <StatusBadge :status="statusOf(row).status">{{ statusOf(row).label }}</StatusBadge>
            </template>
        </DataTable>
    </AppLayout>
</template>
