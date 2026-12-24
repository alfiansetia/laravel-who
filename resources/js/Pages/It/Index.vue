<script setup>
import { computed, ref, watch } from 'vue';
import { Copy, Download, Printer, RefreshCw } from '@lucide/vue';
import AppLayout from '@/components/AppLayout.vue';
import PageHeader from '@/components/PageHeader.vue';
import DataTable from '@/components/DataTable.vue';
import AppModal from '@/components/AppModal.vue';
import ModalTabs from '@/components/ModalTabs.vue';
import CopyButton from '@/components/CopyButton.vue';
import DetailMeta from '@/components/DetailMeta.vue';
import TableToolbar from '@/components/TableToolbar.vue';
import FormField from '@/components/FormField.vue';
import LabelPrint from '@/components/LabelPrint.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import { useClientTable } from '@/composables/useClientTable';
import { useTableQuery } from '@/composables/useTableQuery';
import { useToast } from '@/composables/useToast';
import api from '@/lib/axios';
import { copyRows, copyText, downloadCsv } from '@/lib/export';
import { cleanLotName, formatExpDate, formatOdooDate, getCode, getDesc, odooId, odooName, truncate } from '@/lib/odoo';

const props = defineProps({
    title: { type: String, default: 'IT' },
    filters: { type: Object, default: () => ({}) },
});

const gudangOptions = [
    { label: 'CENTER', value: '5' },
    { label: 'BADSTOCK', value: '760' },
    { label: 'KARANTINA', value: '990' },
    { label: 'CIBUBUR', value: '1310' },
];

const toast = useToast();
const query = useTableQuery((p) => api.get('/it', { params: p }), {
    search: props.filters.search ?? '',
    page: Number(props.filters.page ?? 1),
    filters: { gudang: props.filters.gudang ?? '5', product_search: props.filters.product_search ?? '' },
});
const detailOpen = ref(false);
const detail = ref(null);
const productLines = ref([]);
const lotLines = ref([]);
const selectedProducts = ref([]);
const activeRow = ref(null);
const detailTab = ref('product');
const lotCodeFilter = ref('');
const productTable = useClientTable(null, {
    searchKeys: ['product_id', 'akl_id', 'product_uom_qty', 'quantity_done'],
});
const lotTable = useClientTable(null, {
    searchKeys: ['product_id', 'akl_id', 'lot_id', 'lot_name', 'expired_date', 'qty_done'],
});
const detailTabs = computed(() => [
    { value: 'product', label: 'Product', count: productTable.total.value },
    { value: 'lot', label: 'Product Lot', count: lotTable.total.value },
    { value: 'tabel', label: 'Lot Tabel', count: lotTable.total.value },
]);

const activeCount = computed(() => (query.filters.value.gudang ? 1 : 0) + (query.filters.value.product_search ? 1 : 0));

const searchBox = ref(props.filters.search ?? '');
const productBox = ref(props.filters.product_search ?? '');

function onProductInput(e) {
    productBox.value = e.target.value;
    query.setFilters({ product_search: e.target.value }, 1000);
}

function resetFilter() {
    searchBox.value = '';
    productBox.value = '';
    query.setSearch('', 0);
    query.setFilters({ gudang: '5', product_search: '' });
}

const columns = [
    { key: 'name', label: 'No IT', mono: true },
    { key: 'force_date', label: 'FDate' },
    { key: 'location_dest_id', label: 'Destination' },
    { key: 'origin', label: 'SC' },
    { key: 'state', label: 'Status', align: 'center' },
    { key: 'note_to_wh', label: 'Note WH' },
    { key: 'note_itr', label: 'Note IT' },
    { key: 'aksi', label: 'Action', align: 'center' },
];
const productColumns = [
    { key: 'code', label: 'Code', mono: true },
    { key: 'desc', label: 'Desc' },
    { key: 'product', label: 'Product' },
    { key: 'akl', label: 'AKL' },
    { key: 'qty', label: 'Qty', align: 'center' },
    { key: 'qty_done', label: 'Qty Done', align: 'center' },
];
const lotColumns = [
    { key: 'code', label: 'Code', mono: true },
    { key: 'desc', label: 'Desc' },
    { key: 'product', label: 'Product' },
    { key: 'akl', label: 'AKL' },
    { key: 'lot', label: 'Lot/SN/ED' },
    { key: 'qty', label: 'Qty', align: 'center' },
];

const perPageOptions = [10, 25, 50, 100, 500, 1000];

const aklMap = computed(() => {
    const map = {};
    productLines.value.forEach((l) => {
        const pid = Array.isArray(l.product_id) ? l.product_id[0] : null;
        if (pid) {
            map[pid] = odooName(l.akl_id);
        }
    });
    return map;
});

const lotCodeOptions = computed(() => {
    const codes = [...new Set(lotLines.value.map((l) => getCode(odooName(l.product_id))).filter(Boolean))].sort();
    return [{ label: 'All Products', value: '' }, ...codes.map((c) => ({ label: c, value: c }))];
});

const filteredLots = computed(() => {
    if (!lotCodeFilter.value) {
        return lotLines.value;
    }
    return lotLines.value.filter((l) => getCode(odooName(l.product_id)) === lotCodeFilter.value);
});

function applyLotCodeFilter() {
    lotTable.setRows(filteredLots.value);
}

watch(lotCodeFilter, applyLotCodeFilter);

const productSearchBox = ref('');
const lotSearchBox = ref('');

function onProductSearchInput(e) {
    productSearchBox.value = e.target.value;
    productTable.setSearch(e.target.value);
}

function onLotSearchInput(e) {
    lotSearchBox.value = e.target.value;
    lotTable.setSearch(e.target.value);
}

const productExportRows = computed(() => productTable.filtered.value.map((row) => ({
    code: getCode(odooName(row.product_id)),
    desc: getDesc(odooName(row.product_id)),
    product: odooName(row.product_id),
    akl: odooName(row.akl_id),
    qty: row.product_uom_qty ?? 0,
    qty_done: row.quantity_done ?? 0,
})));

const labelItems = computed(() => {
    const picked = new Set((selectedProducts.value ?? []).map(String));
    return productTable.filtered.value
        .filter((row) => picked.size === 0 || picked.has(String(row.id ?? '')))
        .map((row) => ({
            code: getCode(odooName(row.product_id)),
            name: getDesc(odooName(row.product_id)),
            qty: Number(row.product_uom_qty ?? 0),
        }));
});

const labelTitle = computed(() => `Label IT ${detail?.value?.name ?? activeRow?.value?.name ?? ''}`);

let detailSeq = 0;

const lotExportRows = computed(() => lotTable.filtered.value.map((row) => {
    const pid = Array.isArray(row.product_id) ? row.product_id[0] : -1;
    return {
        code: getCode(odooName(row.product_id)),
        desc: getDesc(odooName(row.product_id)),
        product: odooName(row.product_id),
        akl: aklMap.value[pid] ?? '-',
        lot: lotLabel(row),
        qty: row.qty_done ?? 0,
    };
}));

// Lot/SN digabung dengan ED: `LOT/2028.01.31`.
// IT memakai `expired_date`; bila kosong/false cukup lot saja.
function lotLabel(row) {
    const lot = cleanLotName(odooName(row.lot_id) !== '-' ? odooName(row.lot_id) : (row.lot_name || ''));
    const exp = formatExpDate(row.expired_date);
    if (!lot) {
        return exp || '';
    }
    return exp ? `${lot}/${exp}` : lot;
}

// ---- Tab Lot Tabel: lot per produk disusun per kolom (untuk lampiran Excel) ----
// Tiap produk mulai kolom baru; lot suatu produk dipecah per kolom maks `tabelRowsPerCol` baris.
// Misal produk A 13 lot → kolom 1 = 10 baris, kolom 2 = 3 baris; produk B 5 lot → kolom 3 = 5 baris
// (tidak lanjut ke bawah di kolom 2 produk A).
const tabelRowsPerCol = ref(10);

function normalizeTabelRows(value) {
    const n = parseInt(value, 10);
    if (Number.isNaN(n)) {
        return 10;
    }
    return Math.min(100, Math.max(1, n));
}

const tabelLots = computed(() => lotTable.filtered.value.map((row) => lotLabel(row)));

// Kolom-kolom hasil pecahan per produk, urutan produk = urutan pertama muncul di daftar lot.
const tabelColumns = computed(() => {
    const per = normalizeTabelRows(tabelRowsPerCol.value);
    const groups = new Map();
    for (const row of lotTable.filtered.value) {
        const key = odooId(row.product_id) || odooName(row.product_id);
        if (!groups.has(key)) {
            groups.set(key, []);
        }
        groups.get(key).push(lotLabel(row));
    }
    const columns = [];
    for (const lots of groups.values()) {
        for (let i = 0; i < lots.length; i += per) {
            columns.push(lots.slice(i, i + per));
        }
    }
    return columns;
});
const tabelColCount = computed(() => tabelColumns.value.length);
const tabelGrid = computed(() => {
    const cols = tabelColumns.value;
    const per = normalizeTabelRows(tabelRowsPerCol.value);
    if (cols.length === 0) {
        return [];
    }
    const grid = [];
    for (let r = 0; r < per; r++) {
        const line = cols.map((col) => col[r] ?? '');
        // Buang baris kosong di ekor (semua kolom di baris ini sudah habis).
        if (line.some((v) => v !== '')) {
            grid.push(line);
        }
    }
    return grid;
});
const tabelExportCols = computed(() => Array.from({ length: tabelColCount.value }, (_, i) => `kolom${i + 1}`));
const tabelExportRows = computed(() => tabelGrid.value.map((line) => {
    const obj = {};
    line.forEach((v, i) => {
        obj[`kolom${i + 1}`] = v;
    });
    return obj;
}));

function copyTabel() {
    if (tabelGrid.value.length === 0) {
        toast.warning('Tidak ada lot untuk disalin.');
        return;
    }
    const text = tabelGrid.value.map((line) => line.join('\t')).join('\n');
    copyText(text, `${tabelLots.value.length} lot (${tabelColCount.value} kolom) disalin, siap paste ke Excel.`);
}

// Nilai relasi/many2one Odoo bisa `[id, nama]`, string, atau `false`.
function textOf(value) {
    if (value === false || value === null || value === undefined || value === '') {
        return '';
    }
    if (Array.isArray(value)) {
        return odooName(value);
    }
    return String(value);
}

function fmt(value) {
    if (!value || value === false) {
        return '';
    }
    return formatOdooDate(value);
}

function joinAddr(parts) {
    return (parts ?? [])
        .filter((v) => v && v !== '-' && v !== false && String(v).trim() !== '')
        .map((v) => String(v).trim())
        .join(', ');
}

// Info header IT di modal: semua copyable via DetailMeta.
const itMetaItems = computed(() => {
    const d = detail.value ?? {};
    const kurir = textOf(d.kurir_id);
    return [
        { label: 'No IT Manual', value: textOf(d.x_studio_no_do_manual) || '-' },
        { label: 'Origin / SC', value: textOf(d.origin) || '-', mono: true },
        { label: 'Partner', value: textOf(d.partner_id) },
        { label: 'Alamat', value: joinAddr([d.partner_address, d.partner_address2, d.partner_address3, d.partner_address4]) || '-' },
        { label: 'Bill To', value: textOf(d.bill_to) },
        { label: 'Ekspedisi', value: textOf(d.ekspedisi_id) },
        { label: 'Kurir', value: kurir === '' ? '-' : (d.kurir_state && d.kurir_state !== '-' ? `${kurir} (${d.kurir_state})` : kurir) },
        { label: 'Source', value: textOf(d.location_id) },
        { label: 'Destination', value: textOf(d.location_dest_id) },
        { label: 'Scheduled', value: fmt(d.scheduled_date) || '-' },
        { label: 'Force Date', value: fmt(d.force_date) || '-' },
        { label: 'Done', value: fmt(d.date_done) || '-' },
        { label: 'Tgl BAST', value: fmt(d.tgl_bast) || '-' },
        { label: 'Tgl Sampai', value: fmt(d.tanggal_sampai) || '-' },
        { label: 'Backorder', value: textOf(d.backorder_id) },
        { label: 'Group', value: textOf(d.group_id) },
        { label: 'Invoice', value: textOf(d.invoice_state) },
        { label: 'No PO', value: textOf(d.no_po ?? d.x_studio_no_po) || '-' },
        { label: 'No SKA', value: textOf(d.no_ska ?? d.x_studio_no_ska) || '-' },
        { label: 'ITR', value: textOf(d.itr_id) },
    ];
});

async function openDetail(row) {
    const seq = ++detailSeq;
    activeRow.value = row;
    detailTab.value = 'product';
    lotCodeFilter.value = '';
    productSearchBox.value = '';
    lotSearchBox.value = '';
    selectedProducts.value = [];
    productTable.setSearch('', 0);
    lotTable.setSearch('', 0);
    productTable.setRows([]);
    lotTable.setRows([]);
    productTable.error.value = '';
    lotTable.error.value = '';
    try {
        const res = await api.get(`/it/${row.id}`, { silent: true, block: true });
        if (seq !== detailSeq) {
            return;
        }
        const body = res.data?.data ?? res.data;
        detail.value = body;
        productLines.value = body.move_ids_detail ?? [];
        lotLines.value = body.move_line_detail ?? [];
        productTable.setRows(productLines.value);
        applyLotCodeFilter();
        detailOpen.value = true;
    } catch (e) {
        if (seq !== detailSeq) {
            return;
        }
        const message = e.response?.data?.message ?? 'Gagal memuat detail IT.';
        productTable.error.value = message;
        lotTable.error.value = message;
        toast.error(message);
    }
}

function printIt(row) {
    window.open(`/it/${row.id}/print`, '_blank');
}

query.fetch();
</script>

<template>
    <AppLayout>
        <PageHeader :title="title" />
        <TableToolbar v-model="searchBox" placeholder="Cari nomor IT..." :active-count="activeCount" @search="query.setSearch" @reset="resetFilter">
            <Button variant="outline" size="sm" @click="query.fetch()"><RefreshCw /> Segarkan</Button>
            <template #filters>
                <FormField label="Gudang">
                    <SearchableSelect :model-value="query.filters.value.gudang" :options="gudangOptions" placeholder="Pilih gudang..." @update:model-value="query.setFilters({ gudang: $event })" />
                </FormField>
                <FormField label="Kode Produk">
                    <Input :model-value="productBox" placeholder="Cari kode produk..." @input="onProductInput" />
                </FormField>
            </template>
        </TableToolbar>
        <DataTable
            :columns="columns"
            :rows="query.rows.value"
            :loading="query.loading.value"
            :error="query.error.value"
            :page="query.page.value"
            :total-pages="query.totalPages.value"
            :total="query.total.value"
            :per-page="query.perPage.value"
            :per-page-options="perPageOptions"
            clickable
            empty-title="IT tidak ditemukan"
            @update:page="query.setPage"
            @update:per-page="query.setPerPage"
            @row-click="openDetail"
        >
            <template #cell-name="{ row }"><b>{{ row.name ?? '-' }}</b></template>
            <template #cell-force_date="{ row }">{{ formatOdooDate(row.force_date) }}</template>
            <template #cell-location_dest_id="{ row }">{{ odooName(row.location_dest_id) }}</template>
            <template #cell-origin="{ row }">{{ row.origin ?? '-' }}</template>
            <template #cell-state="{ row }">{{ row.state ?? '-' }}</template>
            <template #cell-note_to_wh="{ row }">{{ truncate(row.note_to_wh, 40) }}</template>
            <template #cell-note_itr="{ row }">{{ truncate(row.note_itr, 40) }}</template>
            <template #cell-aksi="{ row }">
                <div class="flex justify-center gap-1" @click.stop>
                    <Button variant="outline" size="sm" title="Print IT" @click.stop="printIt(row)"><Printer /></Button>
                </div>
            </template>
        </DataTable>
        <AppModal v-model:open="detailOpen" size="2xl">
            <template #title>
                {{ `Item IT: ${detail?.name ?? activeRow?.name ?? ''}` }}
                <CopyButton :text="detail?.name ?? activeRow?.name ?? ''" label="No IT" />
            </template>
            <ModalTabs v-model="detailTab" :tabs="detailTabs" class="mb-2" />
            <div v-if="detailTab === 'product'">
                <div class="mb-2 flex flex-wrap items-center gap-2">
                    <Input :model-value="productSearchBox" type="search" placeholder="Cari code / produk..." class="max-w-xs" @input="onProductSearchInput" />
                    <Button variant="outline" size="sm" @click="copyRows(productExportRows, ['code', 'desc', 'product', 'akl', 'qty', 'qty_done'], 'item IT')"><Copy /> Salin</Button>
                    <Button variant="outline" size="sm" @click="downloadCsv(`it-${detail?.name ?? activeRow?.name ?? 'detail'}-product`, productExportRows, ['code', 'desc', 'product', 'akl', 'qty', 'qty_done'])"><Download /> CSV</Button>
                    <LabelPrint :items="labelItems" :title="labelTitle" />
                </div>
                <DataTable
                    :columns="productColumns"
                    :rows="productTable.rows.value"
                    :loading="productTable.loading.value"
                    :error="productTable.error.value"
                    :page="productTable.page.value"
                    :total-pages="productTable.totalPages.value"
                    :total="productTable.total.value"
                    :per-page="productTable.perPage.value"
                    :selected="selectedProducts"
                    sortable
                    selectable
                    empty-title="Item tidak ditemukan"
                    empty-message="Ubah kata kunci pencarian. Centang baris bila hanya sebagian item yang mau dicetak."
                    @update:page="productTable.setPage"
                    @update:per-page="productTable.setPerPage"
                    @update:selected="selectedProducts = $event"
                    @sort="productTable.toggleSort"
                >
                    <template #cell-code="{ row }">{{ getCode(odooName(row.product_id)) }}</template>
                    <template #cell-desc="{ row }">{{ getDesc(odooName(row.product_id)) }}</template>
                    <template #cell-product="{ row }">{{ odooName(row.product_id) }}</template>
                    <template #cell-akl="{ row }">{{ odooName(row.akl_id) }}</template>
                    <template #cell-qty="{ row }">{{ row.product_uom_qty ?? 0 }}</template>
                    <template #cell-qty_done="{ row }">{{ row.quantity_done ?? 0 }}</template>
                </DataTable>
            </div>
            <div v-else-if="detailTab === 'lot'">
                <div class="mb-2 grid max-w-xl gap-2 sm:grid-cols-2">
                    <SearchableSelect v-model="lotCodeFilter" :options="lotCodeOptions" placeholder="Select Product Code" />
                    <Button variant="outline" size="sm" @click="lotCodeFilter = ''">Reset</Button>
                </div>
                <div class="mb-2 flex flex-wrap items-center gap-2">
                    <Input :model-value="lotSearchBox" type="search" placeholder="Cari lot..." class="max-w-xs" @input="onLotSearchInput" />
                    <Button variant="outline" size="sm" @click="copyRows(lotExportRows, ['code', 'desc', 'product', 'akl', 'lot', 'qty'], 'lot IT')"><Copy /> Salin</Button>
                    <Button variant="outline" size="sm" @click="downloadCsv(`it-${detail?.name ?? activeRow?.name ?? 'detail'}-lot`, lotExportRows, ['code', 'desc', 'product', 'akl', 'lot', 'qty'])"><Download /> CSV</Button>
                </div>
                <DataTable
                    :columns="lotColumns"
                    :rows="lotTable.rows.value"
                    :loading="lotTable.loading.value"
                    :error="lotTable.error.value"
                    :page="lotTable.page.value"
                    :total-pages="lotTable.totalPages.value"
                    :total="lotTable.total.value"
                    :per-page="lotTable.perPage.value"
                    sortable
                    empty-title="Lot tidak ditemukan"
                    empty-message="Ubah kata kunci pencarian."
                    @update:page="lotTable.setPage"
                    @update:per-page="lotTable.setPerPage"
                    @sort="lotTable.toggleSort"
                >
                    <template #cell-code="{ row }">{{ getCode(odooName(row.product_id)) }}</template>
                    <template #cell-desc="{ row }">{{ getDesc(odooName(row.product_id)) }}</template>
                    <template #cell-product="{ row }">{{ odooName(row.product_id) }}</template>
                    <template #cell-akl="{ row }">{{ aklMap[Array.isArray(row.product_id) ? row.product_id[0] : -1] ?? '-' }}</template>
                    <template #cell-lot="{ row }">{{ lotLabel(row) }}</template>
                    <template #cell-qty="{ row }">{{ row.qty_done ?? 0 }}</template>
                </DataTable>
            </div>
            <div v-else>
                <div class="mb-2 flex flex-wrap items-center gap-2">
                    <div class="grid max-w-xl flex-1 gap-2 sm:grid-cols-2">
                        <SearchableSelect v-model="lotCodeFilter" :options="lotCodeOptions" placeholder="Select Product Code" />
                        <Button variant="outline" size="sm" @click="lotCodeFilter = ''">Reset</Button>
                    </div>
                </div>
                <div class="mb-2 flex flex-wrap items-center gap-2">
                    <Input :model-value="lotSearchBox" type="search" placeholder="Cari lot..." class="max-w-xs" @input="onLotSearchInput" />
                    <label class="flex items-center gap-1 text-sm">Baris/kolom:
                        <Input v-model="tabelRowsPerCol" type="number" min="1" max="100" class="w-20" />
                    </label>
                    <Button variant="outline" size="sm" @click="copyTabel"><Copy /> Salin Tabel</Button>
                    <Button variant="outline" size="sm" @click="downloadCsv(`it-${detail?.name ?? activeRow?.name ?? 'detail'}-lot-tabel`, tabelExportRows, tabelExportCols)"><Download /> CSV</Button>
                    <span class="text-xs text-muted-foreground">{{ tabelLots.length }} lot → {{ tabelColCount }} kolom × {{ normalizeTabelRows(tabelRowsPerCol) }} baris</span>
                </div>
                <div v-if="tabelGrid.length > 0" class="overflow-auto rounded-lg border">
                    <table class="w-full border-collapse text-xs">
                        <thead>
                            <tr class="bg-slate-100">
                                <th v-for="c in tabelColCount" :key="c" class="border px-2 py-1 text-center font-semibold">Kolom {{ c }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(line, r) in tabelGrid" :key="r" class="odd:bg-white even:bg-slate-50">
                                <td v-for="(v, c) in line" :key="c" class="border px-2 py-1 font-mono">{{ v }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p v-else class="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground">Lot tidak ditemukan — pilih produk / ubah kata kunci.</p>
            </div>
            <div class="mt-2 space-y-2 border-t pt-2 text-sm">
                <p><b>Status:</b> <span class="rounded bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-800">{{ detail?.state ?? '-' }}</span></p>
                <DetailMeta :items="itMetaItems" />
                <p><b>Note WH:</b> {{ detail?.note_to_wh ?? '-' }} <CopyButton :text="detail?.note_to_wh ?? ''" label="Note WH" /></p>
                <p><b>Note IT:</b> {{ detail?.note_itr ?? '-' }} <CopyButton :text="detail?.note_itr ?? ''" label="Note IT" /></p>
            </div>
            <template #footer>
                <Button variant="ghost" @click="detailOpen = false">Tutup</Button>
                <Button @click="printIt(activeRow)"><Printer /> Print</Button>
            </template>
        </AppModal>
    </AppLayout>
</template>
