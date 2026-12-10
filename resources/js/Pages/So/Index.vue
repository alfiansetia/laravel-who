<script setup>
import { computed, ref } from 'vue';
import { Check, Copy, Download, Printer, RefreshCw, Truck, X } from '@lucide/vue';
import AppLayout from '@/components/AppLayout.vue';
import PageHeader from '@/components/PageHeader.vue';
import DataTable from '@/components/DataTable.vue';
import AppModal from '@/components/AppModal.vue';
import CopyButton from '@/components/CopyButton.vue';
import DatePicker from '@/components/DatePicker.vue';
import TableToolbar from '@/components/TableToolbar.vue';
import FormField from '@/components/FormField.vue';
import LabelPrint from '@/components/LabelPrint.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import { useClientTable } from '@/composables/useClientTable';
import { useTableQuery } from '@/composables/useTableQuery';
import { useBlock } from '@/composables/useBlock';
import { useConfirm } from '@/composables/useConfirm';
import { useToast } from '@/composables/useToast';
import api from '@/lib/axios';
import { copyRows, downloadCsv } from '@/lib/export';
import { formatOdooDate, isPrinted, odooId, odooName, truncate } from '@/lib/odoo';

const props = defineProps({
    title: { type: String, default: 'SO' },
    filters: { type: Object, default: () => ({}) },
});

const toast = useToast();
const { confirm } = useConfirm();
const { withBlock } = useBlock();
const printOptions = [
    { label: 'Semua', value: '' },
    { label: 'Blm Print OK', value: 'print_ok' },
];
// Backend (SoController) hanya mengenal 'print_ok'; nilai lain (mis. ?filter=Semua
// dari URL/bookmark) diabaikan server tapi dulu ikut dihitung badge. Normalisasi
// ke allowlist agar badge, tampilan select, dan request API selalu konsisten.
const normalizePrintFilter = (v) => {
    const s = String(v ?? '').trim();
    return printOptions.some((o) => o.value === s) ? s : '';
};
const hasValue = (v) => String(v ?? '').trim() !== '';
const query = useTableQuery((p) => api.get('/so', { params: p }), {
    search: props.filters.search ?? '',
    page: Number(props.filters.page ?? 1),
    filters: { note_search: String(props.filters.note_search ?? '').trim(), filter: normalizePrintFilter(props.filters.filter), product_search: String(props.filters.product_search ?? '').trim() },
});
const detailOpen = ref(false);
const detail = ref(null);
const activeRow = ref(null);
const selectedItems = ref([]);
const itemTable = useClientTable(null, {
    searchKeys: ['default_code', 'name', 'product_id', 'unit_price1', 'product_uom_qty', 'qty_delivered'],
});

const activeCount = computed(() => (hasValue(query.filters.value.note_search) ? 1 : 0) + (hasValue(query.filters.value.filter) ? 1 : 0) + (hasValue(query.filters.value.product_search) ? 1 : 0));

function onPrintFilterChange(v) {
    query.setFilters({ filter: normalizePrintFilter(v) });
}

const searchBox = ref(props.filters.search ?? '');
const noteBox = ref(String(props.filters.note_search ?? '').trim());
const productBox = ref(String(props.filters.product_search ?? '').trim());

function onNoteInput(e) {
    const raw = e.target.value ?? '';
    noteBox.value = raw;
    query.setFilters({ note_search: String(raw).trim() }, 1000);
}

function onProductInput(e) {
    const raw = e.target.value ?? '';
    productBox.value = raw;
    query.setFilters({ product_search: String(raw).trim() }, 1000);
}

function resetFilter() {
    searchBox.value = '';
    noteBox.value = '';
    productBox.value = '';
    query.setSearch('', 0);
    query.setFilters({ note_search: '', filter: '', product_search: '' });
}

const columns = [
    { key: 'name', label: 'No SO', mono: true },
    { key: 'date_order', label: 'Date' },
    { key: 'partner_id', label: 'Customer' },
    { key: 'note_to_wh', label: 'Notes' },
    { key: 'delivery_count', label: 'DO', align: 'center' },
    { key: 'aksi', label: 'Action', align: 'center' },
];
const itemColumns = [
    { key: 'default_code', label: 'Code', mono: true },
    { key: 'name', label: 'Desc' },
    { key: 'product_id', label: 'Origin' },
    { key: 'unit_price1', label: 'Price', align: 'right' },
    { key: 'product_uom_qty', label: 'Qty Order', align: 'center' },
    { key: 'qty_delivered', label: 'Qty Delivered', align: 'center' },
];

const perPageOptions = [10, 25, 50, 100, 500, 1000];

const itemSearchBox = ref('');

function onItemSearchInput(e) {
    itemSearchBox.value = e.target.value;
    itemTable.setSearch(e.target.value);
}

const itemExportRows = computed(() => itemTable.filtered.value.map((row) => ({
    code: row.default_code ?? '',
    desc: row.name ?? '',
    origin: odooName(row.product_id),
    price: row.unit_price1 ?? '',
    qty_order: row.product_uom_qty ?? 0,
    qty_delivered: row.qty_delivered ?? 0,
})));

const labelItems = computed(() => {
    const picked = new Set((selectedItems.value ?? []).map(String));
    return itemTable.filtered.value
        .filter((row) => picked.size === 0 || picked.has(String(row.id ?? '')))
        .map((row) => ({
            code: row.default_code ?? '',
            name: row.name ?? '',
            qty: Number(row.product_uom_qty ?? 0),
        }));
});

const labelTitle = computed(() => `Label SO ${detail?.value?.name ?? activeRow?.value?.name ?? ''}`);

function sistemOf(row) {
    const s = String(row.sistem ?? '').trim().toUpperCase();
    return s && s !== '-' ? s : '';
}

function customerOf(row) {
    return String(odooName(row.partner_id)).substring(0, 30);
}

let detailSeq = 0;

function pad2(n) {
    return String(n).padStart(2, '0');
}

// Tanggal lokal browser (zona user = WIB) format Y-m-d — sama kayak SoPicking.
function todayYmd(daysAgo = 0) {
    const d = new Date();
    d.setDate(d.getDate() - daysAgo);
    return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
}

function validYmd(value) {
    return /^\d{4}-\d{2}-\d{2}$/.test(String(value ?? '').trim()) ? String(value).trim() : '';
}

// ---- Modal Cek SO: DO Center per tanggal confirmation (default hari ini) ----
const cekOpen = ref(false);
const cekDate = ref(todayYmd(0));
const cekSearchBox = ref('');
const cekTotal = ref(0);
const cekTable = useClientTable(null, {
    perPage: 50,
    searchKeys: ['name', 'origin', 'partner_id', 'ekspedisi_id', 'confirmation_date_so', 'state', 'note_to_wh', 'note_to_wh_so'],
});
const cekColumns = [
    { key: 'aksi', label: 'Print', align: 'center' },
    { key: 'name', label: 'No DO', mono: true },
    { key: 'origin', label: 'No SO', mono: true },
    { key: 'partner_id', label: 'Customer' },
    { key: 'ekspedisi_id', label: 'Ekspedisi' },
    { key: 'confirmation_date_so', label: 'Tgl Confirmation' },
    { key: 'state', label: 'Status', align: 'center' },
    { key: 'note_to_wh', label: 'Note WH DO' },
    { key: 'note_to_wh_so', label: 'Note WH SO' },
];
const cekExportRows = computed(() => cekTable.filtered.value.map((row) => ({
    no_do: row.name ?? '',
    no_so: row.origin ?? '',
    customer: odooName(row.partner_id),
    ekspedisi: odooName(row.ekspedisi_id),
    tgl_confirmation: formatOdooDate(row.confirmation_date_so ?? row.x_studio_field_0rSR5),
    status: row.state ?? '',
    note_wh_do: row.note_to_wh ?? '',
    note_wh_so: row.note_to_wh_so ?? '',
})));

async function openCek() {
    cekDate.value = todayYmd(0);
    cekSearchBox.value = '';
    cekTable.setSearch('', 0);
    cekTable.setRows([]);
    cekTable.error.value = '';
    // Modal baru tampil setelah fetch berhasil (block overlay dulu selama load).
    const ok = await fetchCek();
    if (ok) {
        cekOpen.value = true;
    }
}

async function fetchCek() {
    if (!cekDate.value) {
        return false;
    }
    try {
        const res = await api.get('/so/cek-do', { params: { date: cekDate.value, per_page: 500 }, block: true });
        const body = res.data ?? {};
        cekTable.setRows(body.data ?? []);
        cekTotal.value = Number(body.total ?? (body.data ?? []).length);
        if (cekTotal.value > (body.data ?? []).length) {
            toast.warning(`Menampilkan ${(body.data ?? []).length} dari ${cekTotal.value} baris.`);
        }

        return true;
    } catch {
        // toast error sudah ditangani interceptor axios
        return false;
    }
}

function onCekDateInput() {
    fetchCek();
}

function onCekSearchInput(e) {
    cekSearchBox.value = e.target.value;
    cekTable.setSearch(e.target.value, 500);
}

function printCekSo(row) {
    const soId = odooId(row.sale_id);
    if (!soId) {
        toast.warning('SO tidak terkait DO ini.');
        return;
    }
    window.open(`/so/${soId}/print`, '_blank');
}

// Baris yang note WH SO-nya belum ada "PRINT OK" ditandai kuning.
function cekRowClass(row) {
    return isPrinted(row.note_to_wh_so) ? '' : 'bg-amber-50';
}

const cekBelumCount = computed(() => cekTable.filtered.value.filter((row) => !isPrinted(row.note_to_wh_so)).length);

async function openDetail(row) {
    const seq = ++detailSeq;
    activeRow.value = row;
    itemSearchBox.value = '';
    selectedItems.value = [];
    itemTable.setSearch('', 0);
    itemTable.setRows([]);
    itemTable.error.value = '';
    try {
        const res = await api.get(`/so/${row.id}`, { silent: true, block: true });
        if (seq !== detailSeq) {
            return;
        }
        const body = res.data?.data ?? res.data;
        detail.value = body;
        itemTable.setRows(body.order_line_detail ?? body.order_line ?? []);
        if (itemTable.total.value === 0) {
            toast.info('SO tidak memiliki item order.');
        }
        detailOpen.value = true;
    } catch (e) {
        if (seq !== detailSeq) {
            return;
        }
        const message = e.response?.data?.message ?? 'Gagal memuat detail SO.';
        itemTable.error.value = message;
        toast.error(message);
    }
}

function printSo(row) {
    window.open(`/so/${row.id}/print`, '_blank');
}

async function markPrint(row, unprint = false) {
    const ok = await confirm({ title: unprint ? 'Batalkan tanda print?' : 'Mark as print?', message: `SO ${row.name ?? ''}`, confirmText: 'Ya, lanjutkan' });
    if (!ok) {
        return;
    }
    await withBlock(async () => {
        try {
            await api.post(`/so/${row.id}/mark-as-${unprint ? 'unprint' : 'print'}`, { note: row.note_to_wh ?? '' });
            toast.success(unprint ? 'Tanda print dihapus.' : 'SO ditandai sudah print.');
            query.fetch();
        } catch (e) {
            toast.error(e.response?.data?.message ?? 'Gagal menandai print.');
        }
    });
}

query.fetch();
</script>

<template>
    <AppLayout>
        <PageHeader :title="title">
            <template #actions>
                <Button variant="outline" size="sm" @click="openCek"><Truck /> Cek SO</Button>
            </template>
        </PageHeader>
        <TableToolbar v-model="searchBox" placeholder="Cari nomor SO..." :active-count="activeCount" @search="query.setSearch" @reset="resetFilter">
            <Button variant="outline" size="sm" @click="query.fetch()"><RefreshCw /> Segarkan</Button>
            <template #filters>
                <FormField label="Notes">
                    <Input :model-value="noteBox" placeholder="Cari Notes..." @input="onNoteInput" />
                </FormField>
                <FormField label="Status Print">
                    <SearchableSelect :model-value="query.filters.value.filter" :options="printOptions" placeholder="Semua" @update:model-value="onPrintFilterChange" />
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
            empty-title="SO tidak ditemukan"
            @update:page="query.setPage"
            @update:per-page="query.setPerPage"
            @row-click="openDetail"
        >
            <template #cell-name="{ row }"><b>{{ row.name ?? '-' }}</b> <span v-if="sistemOf(row)" class="ml-1 rounded bg-indigo-100 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-700">{{ sistemOf(row) }}</span> <span v-if="isPrinted(row.note_to_wh)" class="ml-1 rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-700" title="Sudah PRINT OK">P OK</span></template>
            <template #cell-date_order="{ row }">{{ formatOdooDate(row.date_order) }}</template>
            <template #cell-partner_id="{ row }">{{ customerOf(row) }}</template>
            <template #cell-note_to_wh="{ row }">{{ truncate(row.note_to_wh, 40) }}</template>
            <template #cell-delivery_count="{ row }">{{ row.delivery_count ?? 0 }}</template>
            <template #cell-aksi="{ row }">
                <div class="flex justify-center gap-1" @click.stop>
                    <Button variant="outline" size="sm" title="Print SO" @click.stop="printSo(row)"><Printer /></Button>
                    <Button variant="outline" size="sm" title="Mark As Print" :disabled="isPrinted(row.note_to_wh)" @click.stop="markPrint(row, false)"><Check /></Button>
                    <Button variant="outline" size="sm" title="Mark As Unprint" :disabled="!isPrinted(row.note_to_wh)" @click.stop="markPrint(row, true)"><X /></Button>
                </div>
            </template>
        </DataTable>
        <AppModal v-model:open="detailOpen" size="2xl">
            <template #title>
                {{ `Item SO: ${detail?.name ?? activeRow?.name ?? ''}` }}
                <CopyButton :text="detail?.name ?? activeRow?.name ?? ''" label="No SO" />
            </template>
            <div class="mb-2 flex flex-wrap items-center gap-2">
                <Button size="sm" @click="printSo(activeRow)"><Printer /> Print</Button>
                <Input :model-value="itemSearchBox" type="search" placeholder="Cari code / desc..." class="max-w-xs" @input="onItemSearchInput" />
                <Button variant="outline" size="sm" @click="copyRows(itemExportRows, ['code', 'desc', 'origin', 'price', 'qty_order', 'qty_delivered'], 'item SO')"><Copy /> Salin</Button>
                <Button variant="outline" size="sm" @click="downloadCsv(`so-${detail?.name ?? activeRow?.name ?? 'detail'}`, itemExportRows, ['code', 'desc', 'origin', 'price', 'qty_order', 'qty_delivered'])"><Download /> CSV</Button>
                <LabelPrint :items="labelItems" :title="labelTitle" />
            </div>
            <DataTable
                :columns="itemColumns"
                :rows="itemTable.rows.value"
                :loading="itemTable.loading.value"
                :error="itemTable.error.value"
                :page="itemTable.page.value"
                :total-pages="itemTable.totalPages.value"
                :total="itemTable.total.value"
                :per-page="itemTable.perPage.value"
                :selected="selectedItems"
                sortable
                selectable
                empty-title="Item tidak ditemukan"
                empty-message="Ubah kata kunci pencarian. Centang baris bila hanya sebagian item yang mau dicetak."
                @update:page="itemTable.setPage"
                @update:per-page="itemTable.setPerPage"
                @update:selected="selectedItems = $event"
                @sort="itemTable.toggleSort"
            >
                <template #cell-default_code="{ row }">{{ row.default_code ?? '-' }}</template>
                <template #cell-name="{ row }">{{ row.name ?? '-' }}</template>
                <template #cell-product_id="{ row }">{{ odooName(row.product_id) }}</template>
                <template #cell-unit_price1="{ row }">{{ row.unit_price1 ?? '-' }}</template>
            </DataTable>
            <p class="mt-2 border-t pt-2 text-sm"><b>Notes:</b> {{ detail?.note_to_wh ?? detail?.note ?? '-' }} <CopyButton :text="detail?.note_to_wh ?? detail?.note ?? ''" label="Notes" /></p>
        </AppModal>
        <AppModal v-model:open="cekOpen" size="2xl">
            <template #title>
                Cek SO — DO Center per tanggal
                <CopyButton :text="cekDate" label="Tanggal" />
            </template>
            <div class="mb-2 flex flex-wrap items-center gap-2">
                <DatePicker v-model="cekDate" placeholder="Pilih tanggal..." class="max-w-xs" @change="onCekDateInput" />
                <Button variant="outline" size="sm" @click="fetchCek()"><RefreshCw /> Segarkan</Button>
                <Input :model-value="cekSearchBox" type="search" placeholder="Cari no DO / SO / customer..." class="max-w-xs" @input="onCekSearchInput" />
                <Button variant="outline" size="sm" @click="copyRows(cekExportRows, ['no_do', 'no_so', 'customer', 'ekspedisi', 'tgl_confirmation', 'status', 'note_wh_do', 'note_wh_so'], 'cek SO')"><Copy /> Salin</Button>
                <Button variant="outline" size="sm" @click="downloadCsv(`cek-so-${cekDate}`, cekExportRows, ['no_do', 'no_so', 'customer', 'ekspedisi', 'tgl_confirmation', 'status', 'note_wh_do', 'note_wh_so'])"><Download /> CSV</Button>
            </div>
            <DataTable
                :columns="cekColumns"
                :rows="cekTable.rows.value"
                :loading="cekTable.loading.value"
                :error="cekTable.error.value"
                :page="cekTable.page.value"
                :total-pages="cekTable.totalPages.value"
                :total="cekTable.total.value"
                :per-page="cekTable.perPage.value"
                :row-class="cekRowClass"
                sortable
                empty-title="Tidak ada DO Center di tanggal ini"
                empty-message="Ubah tanggal confirmation."
                @update:page="cekTable.setPage"
                @update:per-page="cekTable.setPerPage"
                @sort="cekTable.toggleSort"
            >
                <template #cell-name="{ row }"><b>{{ row.name ?? '-' }}</b></template>
                <template #cell-origin="{ row }">
                    <span>{{ row.origin ?? '-' }}</span>
                    <span v-if="isPrinted(row.note_to_wh_so)" class="ml-1 rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-700">PRINT OK</span>
                    <span v-else class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800">BELUM PRINT</span>
                </template>
                <template #cell-partner_id="{ row }">{{ customerOf(row) }}</template>
                <template #cell-ekspedisi_id="{ row }">{{ odooName(row.ekspedisi_id) }}</template>
                <template #cell-confirmation_date_so="{ row }">{{ formatOdooDate(row.confirmation_date_so ?? row.x_studio_field_0rSR5) }}</template>
                <template #cell-state="{ row }">{{ row.state ?? '-' }}</template>
                <template #cell-note_to_wh="{ row }">{{ truncate(row.note_to_wh, 40) }}</template>
                <template #cell-note_to_wh_so="{ row }">{{ truncate(row.note_to_wh_so, 40) }}</template>
                <template #cell-aksi="{ row }">
                    <div class="flex justify-center gap-1" @click.stop>
                        <Button variant="outline" size="sm" title="Print SO" @click.stop="printCekSo(row)"><Printer /></Button>
                    </div>
                </template>
            </DataTable>
            <p class="mt-2 border-t pt-2 text-sm">Total {{ cekTotal }} DO Center pada {{ cekDate }}.<span v-if="cekBelumCount > 0" class="ml-1 font-semibold text-amber-700">{{ cekBelumCount }} belum PRINT OK.</span><span v-else class="ml-1 font-semibold text-emerald-700">Semua sudah PRINT OK.</span></p>
        </AppModal>
    </AppLayout>
</template>
