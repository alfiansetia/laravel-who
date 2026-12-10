<script setup>
import { computed, ref, watch } from 'vue';
import { Download, Plus, Search } from '@lucide/vue';
import AppModal from '@/components/AppModal.vue';
import ModalTabs from '@/components/ModalTabs.vue';
import FormField from '@/components/FormField.vue';
import MultiSelect from '@/components/MultiSelect.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import DataTable from '@/components/DataTable.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import { useToast } from '@/composables/useToast';
import { useClientTable } from '@/composables/useClientTable';
import api from '@/lib/axios';
import web from '@/lib/web';
import { getCode, getDesc, odooName, cleanLotName, formatExpDate } from '@/lib/odoo';

const props = defineProps({
    productCode: { type: String, default: '' },
    odooId: { type: [Number, String], default: null },
    existing: { type: Array, default: () => [] },
});
const open = defineModel('open', { type: Boolean, default: false });
const emit = defineEmits(['add']);

const toast = useToast();
const sourceTab = ref('stock');
const sourceTabs = computed(() => [
    { value: 'stock', label: 'Stock', count: null },
    { value: 'do', label: 'DO', count: null },
    { value: 'ri', label: 'RI', count: null },
]);

const existingSet = computed(() => new Set((props.existing ?? []).map((s) => String(s).trim())));

// ---------- Stock ----------
const stockRows = ref([]);
const stockLoading = ref(false);
const stockLoaded = ref(false);
const stockSelected = ref([]);
const stockTable = useClientTable(null, { searchKeys: ['lot', 'location', 'expired'], perPage: 100 });
const stockLocations = ref(['center']);
const stockLocationOptions = [
    { label: 'CENTER', value: 'center' },
    { label: 'CIBUBUR', value: 'cbb' },
    { label: 'KARANTINA', value: 'krtn' },
    { label: 'BADSTOCK', value: 'badstock' },
    { label: 'DEMO', value: 'demo' },
];

async function loadStock() {
    if (!props.odooId) {
        return;
    }
    stockLoading.value = true;
    try {
        const res = await web.get('/kargan-units/stock-lots', { params: { odoo_id: props.odooId, location: stockLocations.value.join(',') }, silent: true, block: true });
        const body = res.data?.data ?? res.data;
        const list = (Array.isArray(body) ? body : (body.data ?? [])).map((r) => ({
            ...r,
            _key: `${r.location ?? ''}||${r.lot ?? ''}`,
        }));
        stockRows.value = list;
        stockTable.setRows(list);
        stockLoaded.value = true;
        if (!list.length) {
            toast.warning('Tidak ada lot/SN di stock untuk product ini.');
        }
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal memuat lot stock.');
    } finally {
        stockLoading.value = false;
    }
}

// ---------- DO / RI ----------
const keyword = ref('');
const docOptions = ref([]);
const docLoading = ref(false);
const selectedDocId = ref('');
const docDetail = ref(null);
const docLoadingDetail = ref(false);
const docSelected = ref([]);
const doGudang = ref('2');
const riGudang = ref('1');

const doGudangOptions = [
    { label: 'CENTER', value: '2' },
    { label: 'BAD STOCK', value: '757' },
    { label: 'DEMO', value: '762' },
    { label: 'MARKETING', value: '872' },
    { label: 'SERVICE', value: '882' },
    { label: 'SPAREPART', value: '887' },
];
const riGudangOptions = [
    { label: 'CENTER', value: '1' },
    { label: 'BAD STOCK', value: '756' },
    { label: 'DEMO', value: '761' },
    { label: 'MARKETING', value: '871' },
    { label: 'SERVICE', value: '881' },
    { label: 'SPAREPART', value: '886' },
];
const gudangOptions = computed(() => (sourceTab.value === 'do' ? doGudangOptions : riGudangOptions));
const gudang = computed({
    get: () => (sourceTab.value === 'do' ? doGudang.value : riGudang.value),
    set: (v) => {
        if (sourceTab.value === 'do') {
            doGudang.value = v;
        } else {
            riGudang.value = v;
        }
    },
});

function endpoint() {
    return sourceTab.value === 'do' ? '/do' : '/ri';
}

function docLabel(d) {
    let name = d.name ?? d.id;
    if (d.origin) {
        name += ` (${d.origin})`;
    }
    const partner = odooName(d.partner_id);
    if (partner && partner !== '-') {
        name += ` ${partner}`.slice(0, 60);
    }
    return name;
}

async function searchDoc(val) {
    if (val !== undefined && val !== null) {
        keyword.value = val;
    }
    if (!keyword.value || keyword.value.length < 1) {
        return;
    }
    docLoading.value = true;
    try {
        const res = await api.get(endpoint(), {
            params: { search: keyword.value, per_page: 20, gudang: gudang.value },
            silent: true,
            block: true,
        });
        const body = res.data?.data ?? res.data ?? [];
        const list = Array.isArray(body) ? body : (body.data ?? []);
        docOptions.value = list.map((d) => ({ label: docLabel(d), value: String(d.id) }));
    } catch {
        docOptions.value = [];
        toast.error('Gagal memuat dokumen.');
    } finally {
        docLoading.value = false;
    }
}

function docLotLabel(row) {
    const raw = odooName(row.lot_id) !== '-' ? odooName(row.lot_id) : row.lot_name || '';
    const lot = cleanLotName(raw);
    const exp = formatExpDate(sourceTab.value === 'do' ? row.expired_date_do : row.expired_date);
    if (!lot || lot === '-') {
        return exp || '';
    }
    return exp ? `${lot}/${exp}` : lot;
}

const wantCode = computed(() => String(props.productCode ?? '').trim().toUpperCase());

const docRows = computed(() => {
    const lines = sourceTab.value === 'do' ? (docDetail.value?.move_line_detail ?? []) : (docDetail.value?.move_line_ids_without_package_detail ?? []);
    return lines
        .map((l, i) => {
            const code = getCode(odooName(l.product_id)).trim().toUpperCase();
            return {
                _key: `${sourceTab.value}-${selectedDocId.value}-${i}`,
                code,
                desc: getDesc(odooName(l.product_id)),
                lot: docLotLabel(l),
                qty: l.qty_done ?? l.product_uom_qty ?? 0,
                match: code !== '' && code === wantCode.value,
            };
        })
        .filter((r) => r.match && r.lot);
});

const docTable = useClientTable(null, { searchKeys: ['code', 'desc', 'lot'], perPage: 100 });
watch(docRows, (rows) => docTable.setRows(rows));

async function pickDoc(val) {
    selectedDocId.value = val;
    docSelected.value = [];
    docDetail.value = null;
    if (!val) {
        return;
    }
    docLoadingDetail.value = true;
    try {
        const res = await api.get(`${endpoint()}/${val}`, { block: true, silent: true });
        docDetail.value = res.data?.data ?? res.data;
        if (!docRows.value.length) {
            toast.warning('Dokumen tidak punya lot/SN untuk product ini.');
        }
    } catch {
        toast.error('Gagal memuat detail dokumen.');
    } finally {
        docLoadingDetail.value = false;
    }
}

function switchTab(v) {
    sourceTab.value = v;
    if (v === 'stock' && !stockLoaded.value) {
        loadStock();
    }
    if (v !== 'stock') {
        keyword.value = v === 'do' ? 'CENT/OUT/' : 'CENT/IN/';
        docOptions.value = [];
        selectedDocId.value = '';
        docDetail.value = null;
        docSelected.value = [];
    }
}

watch(open, (v) => {
    if (!v) {
        return;
    }
    stockSelected.value = [];
    docSelected.value = [];
    if (sourceTab.value === 'stock' && !stockLoaded.value) {
        loadStock();
    }
});
watch(() => props.odooId, () => {
    stockLoaded.value = false;
    stockRows.value = [];
    stockSelected.value = [];
});

// ---------- Tambah ----------
const activeSelectedCount = computed(() => (sourceTab.value === 'stock' ? stockSelected.value : docSelected.value).length);
const activeFilteredTotal = computed(() => (sourceTab.value === 'stock' ? stockTable.total.value : docTable.total.value));

/** Pilih semua hasil filter sekaligus (lintas halaman) — untuk bulk 500 SN. */
function selectAllFiltered() {
    const table = sourceTab.value === 'stock' ? stockTable : docTable;
    const keys = table.filtered.value.map((r) => String(r._key));
    if (sourceTab.value === 'stock') {
        stockSelected.value = keys;
    } else {
        docSelected.value = keys;
    }
}

function addSelected() {
    let sns = [];
    if (sourceTab.value === 'stock') {
        const byKey = new Map(stockRows.value.map((r) => [`${r.location}||${r.lot}`, r]));
        sns = stockSelected.value.map((k) => byKey.get(String(k))?.lot).filter(Boolean).map((s) => String(s).trim());
    } else {
        const byKey = new Map(docRows.value.map((r) => [String(r._key), r]));
        sns = docSelected.value.map((k) => byKey.get(String(k))?.lot).filter(Boolean).map((s) => String(s).trim());
    }
    const fresh = [...new Set(sns)].filter((s) => s && !existingSet.value.has(s));
    if (!fresh.length) {
        toast.warning(sns.length ? 'SN terpilih sudah ada semua di form.' : 'Pilih minimal 1 SN.');
        return;
    }
    emit('add', fresh);
    stockSelected.value = [];
    docSelected.value = [];
}

const stockColumns = [
    { key: 'lot', label: 'Lot / SN', mono: true },
    { key: 'location', label: 'Lokasi' },
    { key: 'expired', label: 'ED', align: 'center' },
    { key: 'quantity', label: 'Qty', align: 'center' },
];
const docColumns = [
    { key: 'code', label: 'Kode', mono: true },
    { key: 'desc', label: 'Produk' },
    { key: 'lot', label: 'Lot / SN', mono: true },
    { key: 'qty', label: 'Qty', align: 'center' },
];
</script>

<template>
    <AppModal v-model:open="open" title="Ambil SN dari Stock / DO / RI" size="2xl" persistent>
        <ModalTabs v-model="sourceTab" :tabs="sourceTabs" class="mb-3" @update:model-value="switchTab" />
        <p class="mb-2 text-xs text-slate-500">Hanya lot untuk product <b class="font-mono">{{ productCode || '-' }}</b> yang ditampilkan. SN yang sudah ada di form dilewati otomatis.</p>
        <div class="mb-3 flex flex-wrap items-center gap-2 rounded-lg border bg-slate-50 px-3 py-2">
            <Button :disabled="!activeSelectedCount" @click="addSelected"><Plus /> Tambah ke SN{{ activeSelectedCount ? ` (${activeSelectedCount})` : '' }}</Button>
            <span class="text-xs text-slate-500">Langsung tersimpan, modal tidak tertutup.</span>
            <Button variant="ghost" size="sm" class="ml-auto" @click="open = false">Tutup</Button>
        </div>

        <div v-if="sourceTab === 'stock'">
            <div v-if="!odooId" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">Product ini belum terhubung ke Odoo (tanpa odoo_id), SN stock tidak bisa dimuat. Pakai tab DO/RI atau isi manual.</div>
            <template v-else>
                <div class="mb-2 flex flex-wrap items-center gap-2">
                    <MultiSelect v-model="stockLocations" :options="stockLocationOptions" placeholder="Lokasi..." @update:model-value="loadStock" />
                    <Button variant="outline" size="sm" @click="loadStock">Muat Ulang Stock</Button>
                    <Input :model-value="stockTable.search.value" type="search" placeholder="Saring lot / lokasi..." class="max-w-xs" @input="stockTable.setSearch($event.target.value, 300)" />
                    <Button variant="outline" size="sm" :disabled="!activeFilteredTotal" @click="selectAllFiltered">Pilih semua{{ activeFilteredTotal ? ` (${activeFilteredTotal})` : '' }}</Button>
                    <span class="text-xs text-slate-500">{{ stockRows.length }} lot ditemukan</span>
                </div>
                <DataTable
                    :columns="stockColumns"
                    :rows="stockTable.rows.value"
                    :loading="stockLoading"
                    :page="stockTable.page.value"
                    :total-pages="stockTable.totalPages.value"
                    :total="stockTable.total.value"
                    :per-page="stockTable.perPage.value"
                    :per-page-options="[25, 50, 100, 500]"
                    :selected="stockSelected"
                    selectable
                    row-key="_key"
                    empty-title="Belum ada lot"
                    empty-message="Stock product ini tidak punya lot/SN."
                    @update:page="stockTable.setPage"
                    @update:per-page="stockTable.setPerPage"
                    @update:selected="stockSelected = $event"
                >
                    <template #cell-lot="{ row }">{{ row.lot || '-' }}<span v-if="existingSet.has(String(row.lot ?? '').trim())" class="ml-1 text-[11px] text-slate-400">(sudah ada)</span></template>
                    <template #cell-location="{ row }">{{ row.location ?? '-' }}</template>
                    <template #cell-expired="{ row }">{{ row.expired && row.expired !== 'False' ? row.expired : '-' }}</template>
                    <template #cell-quantity="{ row }">{{ row.quantity ?? '-' }}</template>
                </DataTable>
            </template>
        </div>

        <div v-else>
            <div class="grid gap-3 sm:grid-cols-2">
                <FormField :label="sourceTab === 'do' ? 'Gudang DO' : 'Gudang RI'">
                    <SearchableSelect :model-value="gudang" :options="gudangOptions" placeholder="Pilih gudang..." @update:model-value="(v) => { gudang = v; searchDoc(keyword); }" />
                </FormField>
                <FormField label="Cari Nomor Dokumen">
                    <div class="flex gap-2">
                        <Input v-model="keyword" :placeholder="sourceTab === 'do' ? 'CENT/OUT/...' : 'CENT/IN/...'" class="flex-1" @keyup.enter="searchDoc(keyword)" />
                        <Button variant="outline" size="sm" @click="searchDoc(keyword)"><Search /> GET</Button>
                    </div>
                </FormField>
                <FormField label="Pilih Hasil Pencarian" class="sm:col-span-2">
                    <SearchableSelect :model-value="selectedDocId" :options="docOptions" :loading="docLoading" placeholder="Ketik lalu pilih dokumen..." @update:model-value="pickDoc" @search="searchDoc" />
                </FormField>
            </div>
            <div class="mt-2">
                <div class="mb-2 flex flex-wrap items-center gap-2">
                    <Input :model-value="docTable.search.value" type="search" placeholder="Saring kode / lot..." class="max-w-xs" @input="docTable.setSearch($event.target.value, 300)" />
                    <Button variant="outline" size="sm" :disabled="!activeFilteredTotal" @click="selectAllFiltered">Pilih semua{{ activeFilteredTotal ? ` (${activeFilteredTotal})` : '' }}</Button>
                    <span class="text-xs text-slate-500">Hanya lot product ini yang tampil. Cari untuk menyaring, lalu pilih semua.</span>
                </div>
                <DataTable
                    :columns="docColumns"
                    :rows="docTable.rows.value"
                    :loading="docLoadingDetail"
                    :page="docTable.page.value"
                    :total-pages="docTable.totalPages.value"
                    :total="docTable.total.value"
                    :per-page="docTable.perPage.value"
                    :per-page-options="[25, 50, 100, 500]"
                    :selected="docSelected"
                    selectable
                    row-key="_key"
                    empty-title="Belum ada lot"
                    empty-message="Pilih dokumen dulu, hanya lot product ini yang tampil."
                    @update:page="docTable.setPage"
                    @update:per-page="docTable.setPerPage"
                    @update:selected="docSelected = $event"
                >
                    <template #cell-code="{ row }">{{ row.code || '-' }}</template>
                    <template #cell-desc="{ row }">{{ row.desc || '-' }}</template>
                    <template #cell-lot="{ row }">{{ row.lot || '-' }}<span v-if="existingSet.has(String(row.lot ?? '').trim())" class="ml-1 text-[11px] text-slate-400">(sudah ada)</span></template>
                    <template #cell-qty="{ row }">{{ row.qty ?? '-' }}</template>
                </DataTable>
            </div>
        </div>

        <template #footer>
            <Button variant="ghost" @click="open = false">Tutup</Button>
            <Button :disabled="!activeSelectedCount" @click="addSelected"><Plus /> Tambah ke SN{{ activeSelectedCount ? ` (${activeSelectedCount})` : '' }}</Button>
        </template>
    </AppModal>
</template>
