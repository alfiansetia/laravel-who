<script setup>
import { computed, ref } from 'vue';
import { CalendarClock, FileSpreadsheet, List, Printer, Plus, RefreshCw, Save, Search, Table, Trash2, Upload } from '@lucide/vue';
import AppLayout from '@/components/AppLayout.vue';
import PageHeader from '@/components/PageHeader.vue';
import DataTable from '@/components/DataTable.vue';
import AppModal from '@/components/AppModal.vue';
import TableToolbar from '@/components/TableToolbar.vue';
import FormField from '@/components/FormField.vue';
import ModalTabs from '@/components/ModalTabs.vue';
import DatePicker from '@/components/DatePicker.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import MultiSelect from '@/components/MultiSelect.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Textarea from '@/components/ui/Textarea.vue';
import { useTableQuery } from '@/composables/useTableQuery';
import { useConfirm } from '@/composables/useConfirm';
import { useToast } from '@/composables/useToast';
import web from '@/lib/web';
import { formatDate, formatNumber, todayYmd } from '@/lib/format';

const props = defineProps({
    title: { type: String, default: 'ED Pendek' },
    filters: { type: Object, default: () => ({}) },
    products: { type: Array, default: () => [] },
});

const toast = useToast();
const { confirm } = useConfirm();

const initialReportDate = String(props.filters.report_date ?? todayYmd()).slice(0, 10);
const reportDateFilter = ref(initialReportDate);

const query = useTableQuery((p) => web.get('/ed-pendeks', { params: p }), {
    search: props.filters.search ?? '',
    page: Number(props.filters.page ?? 1),
    filters: { report_date: initialReportDate },
});
const selected = ref([]);
const searchBox = ref(props.filters.search ?? '');

// Tampilan laporan statis ala print: semua baris satu tanggal tanpa paging
// dan tanpa baris jeda antar-item. Dimuat lazy saat dibuka, lalu ikut
// ter-refresh setiap ada perubahan data (seperti grouping di APAR).
const viewMode = ref('table');
const reportRows = ref([]);
const reportLoading = ref(false);
const reportError = ref('');
const reportLoaded = ref(false);
let reportRun = 0;
let reportDebounce = null;
const qtySavePromises = new Set();

const reportItemCount = computed(() => reportRows.value.filter((row) => row._isFirst).length);

async function loadReportRows(search = searchBox.value) {
    if (!reportDateFilter.value) {
        reportRows.value = [];
        toast.warning('Pilih tanggal laporan dulu untuk tampilan laporan statis.');
        return;
    }
    const run = ++reportRun;
    // Jangan sampai reload membaca qty lama saat autosave edit qty masih berjalan.
    if (qtySavePromises.size > 0) {
        await Promise.allSettled([...qtySavePromises]);
    }
    if (run !== reportRun) {
        return;
    }
    reportLoaded.value = true;
    reportLoading.value = true;
    reportError.value = '';
    try {
        const res = await web.get('/ed-pendeks/by-date', {
            params: { report_date: reportDateFilter.value, search: String(search ?? '').trim() || undefined },
            silent: true,
        });
        if (run !== reportRun) {
            return;
        }
        const rows = res.data?.data ?? [];
        let no = 0;
        let prevItemCode = null;
        reportRows.value = rows.map((row) => {
            const isFirst = row.item_code !== prevItemCode;
            prevItemCode = row.item_code;
            if (isFirst) {
                no++;
            }
            return { ...row, _isFirst: isFirst, _no: isFirst ? no : null, _savedQty: Number(row.qty ?? 0), _savingQty: false };
        });
    } catch (e) {
        if (run !== reportRun) {
            return;
        }
        reportRows.value = [];
        reportError.value = e.response?.data?.message ?? 'Gagal memuat laporan statis.';
        toast.error(reportError.value);
    } finally {
        if (run === reportRun) {
            reportLoading.value = false;
        }
    }
}

function setView(mode) {
    viewMode.value = mode;
    if (mode === 'report') {
        loadReportRows();
    } else {
        // Segarkan tabel utama supaya perubahan qty dari tampilan statis ikut terlihat.
        query.fetch();
    }
}

function refreshCurrent() {
    if (viewMode.value === 'report') {
        loadReportRows();
    } else {
        query.fetch();
    }
}

function refreshReport() {
    if (reportLoaded.value) {
        loadReportRows();
    }
}

// Simpan qty satu baris langsung ke DB (blur / Enter di input Qty tampilan statis).
async function saveReportQty(row) {
    if (!row || row._savingQty) {
        return;
    }
    const qty = Math.max(0, Math.round(Number(row.qty) || 0));
    if (qty === Number(row._savedQty ?? 0)) {
        row.qty = qty;
        return;
    }
    row._savingQty = true;
    const payload = {
        report_date: String(row.report_date ?? '').slice(0, 10),
        product_id: row.product_id ? Number(row.product_id) : null,
        item_code: row.item_code ?? '',
        description: row.description ?? '',
        parent_code: row.parent_code ?? '',
        lot_number: row.lot_number ?? '',
        expiry_date: row.expiry_date ? String(row.expiry_date).slice(0, 10) : null,
        expiry_is_month_only: Boolean(row.expiry_is_month_only),
        qty,
        remark: row.remark ?? '',
    };
    const request = web.put(`/ed-pendeks/${row.id}`, payload, { block: false, silent: true })
        .then(() => {
            row.qty = qty;
            row._savedQty = qty;
        })
        .catch((e) => {
            row.qty = row._savedQty;
            toast.error(e.response?.data?.message ?? 'Gagal menyimpan qty.');
        })
        .finally(() => {
            row._savingQty = false;
            qtySavePromises.delete(request);
        });
    qtySavePromises.add(request);
    await request;
}

function onSearch(value) {
    query.setSearch(value);
    clearTimeout(reportDebounce);
    reportDebounce = setTimeout(() => {
        if (reportLoaded.value) {
            loadReportRows(value);
        }
    }, 1000);
}

function onReportDateChange(value) {
    reportDateFilter.value = value ?? '';
    query.setFilters({ report_date: reportDateFilter.value });
    refreshReport();
}

const columns = [
    { key: 'report_date', label: 'Tgl Laporan', mono: true },
    { key: 'item_code', label: 'Item' },
    { key: 'description', label: 'Description', wrap: true, maxWidth: '300px' },
    { key: 'lot_number', label: 'Lot / Ed', wrap: true, maxWidth: '220px' },
    { key: 'qty', label: 'Qty', align: 'right' },
    { key: 'remark', label: 'Remark', wrap: true, maxWidth: '180px' },
    { key: 'status', label: 'Status' },
];
const perPageOptions = [10, 25, 50, 100, 200];

function formatEd(row) {
    const lot = row.lot_number ?? '';
    if (!row.expiry_date) {
        return lot || '-';
    }
    const expiry = String(row.expiry_date).slice(0, row.expiry_is_month_only ? 7 : 10).replaceAll('-', '.');
    return `${lot} / Ed. ${expiry}`;
}

function statusOf(row) {
    if (!row.expiry_date) {
        return null;
    }
    const expiry = String(row.expiry_date).slice(0, 10);
    const reportDate = String(row.report_date ?? '').slice(0, 10);
    if (!reportDate) {
        return null;
    }
    // Sama seperti print/export: ED bulan-saja dibandingkan per bulan
    // terhadap tanggal laporan baris ini, bukan hari ini.
    if (row.expiry_is_month_only) {
        if (reportDate.slice(0, 7) > expiry.slice(0, 7)) {
            return { status: 'danger', label: 'Expired' };
        }
        if (reportDate.slice(0, 7) === expiry.slice(0, 7)) {
            return { status: 'warning', label: 'Mendekati Expired' };
        }
        return null;
    }
    if (expiry <= reportDate) {
        return { status: 'danger', label: 'Expired' };
    }
    if (expiry.slice(0, 7) === reportDate.slice(0, 7)) {
        return { status: 'warning', label: 'Mendekati Expired' };
    }
    return null;
}

// Sama seperti print: Qty Expired latar merah, Mendekati Expired kuning;
// remark kosong pada baris expired ditampilkan "Expired".
function reportQtyClass(row) {
    const status = statusOf(row)?.status;
    return status === 'danger' ? 'bg-red-500' : status === 'warning' ? 'bg-yellow-300' : '';
}

function reportRemark(row) {
    const remark = String(row.remark ?? '').trim();
    if (remark) {
        return remark;
    }
    return statusOf(row)?.status === 'danger' ? 'Expired' : '';
}

const modalOpen = ref(false);
const isEdit = ref(false);
const editId = ref(null);
const form = ref(emptyForm());
const errors = ref({});

const productOptions = computed(() =>
    props.products.map((p) => ({ label: `[${p.code}] ${p.name}`, value: String(p.id) })),
);
const knownProducts = computed(() =>
    new Map(props.products.map((p) => [String(p.id), { code: p.code ?? '', name: p.name ?? '' }])),
);

function emptyForm() {
    return {
        report_date: todayYmd(),
        product_id: '',
        item_code: '',
        description: '',
        parent_code: '',
        lot_number: '',
        expiry_date: '',
        expiry_is_month_only: false,
        qty: '',
        remark: '',
    };
}

function onProductChange(value) {
    form.value.product_id = value ? String(value) : '';
    if (!value) {
        return;
    }
    const info = knownProducts.value.get(String(value));
    if (info) {
        form.value.item_code = info.code;
        form.value.description = info.name;
    }
}

function openAdd() {
    isEdit.value = false;
    editId.value = null;
    form.value = emptyForm();
    errors.value = {};
    modalOpen.value = true;
}

function openEdit(row) {
    isEdit.value = true;
    editId.value = row.id;
    form.value = {
        report_date: String(row.report_date ?? '').slice(0, 10),
        product_id: row.product_id ? String(row.product_id) : '',
        item_code: row.item_code ?? '',
        description: row.description ?? '',
        parent_code: row.parent_code ?? '',
        lot_number: row.lot_number ?? '',
        expiry_date: row.expiry_date ? String(row.expiry_date).slice(0, 10) : '',
        expiry_is_month_only: Boolean(row.expiry_is_month_only),
        qty: row.qty ?? '',
        remark: row.remark ?? '',
    };
    errors.value = {};
    modalOpen.value = true;
}

async function save() {
    errors.value = {};
    const payload = {
        report_date: form.value.report_date ?? '',
        product_id: form.value.product_id ? Number(form.value.product_id) : null,
        item_code: form.value.item_code ?? '',
        description: form.value.description ?? '',
        parent_code: form.value.parent_code ?? '',
        lot_number: form.value.lot_number ?? '',
        expiry_date: form.value.expiry_date || null,
        expiry_is_month_only: Boolean(form.value.expiry_is_month_only),
        qty: form.value.qty === '' || form.value.qty === null ? 0 : Number(form.value.qty),
        remark: form.value.remark ?? '',
    };
    try {
        if (isEdit.value) {
            await web.put(`/ed-pendeks/${editId.value}`, payload, { block: true, silent: true });
            toast.success('ED Pendek diperbarui.');
        } else {
            await web.post('/ed-pendeks', payload, { block: true, silent: true });
            toast.success('ED Pendek ditambahkan.');
        }
        modalOpen.value = false;
        if (payload.report_date !== reportDateFilter.value) {
            reportDateFilter.value = payload.report_date;
            query.setFilters({ report_date: payload.report_date });
        } else {
            query.fetch();
        }
        refreshReport();
    } catch (e) {
        if (e.response?.status === 422) {
            errors.value = e.response.data?.errors ?? {};
            toast.error(e.response.data?.message ?? 'Periksa kembali isian ED Pendek.');
        } else {
            toast.error(e.response?.data?.message ?? 'Gagal menyimpan ED Pendek.');
        }
    }
}

async function deleteBatch() {
    if (selected.value.length === 0) {
        toast.warning('Pilih minimal 1 data untuk dihapus.');
        return;
    }
    const ok = await confirm({
        title: `Hapus ${selected.value.length} ED Pendek?`,
        message: 'Baris lot yang dipilih akan dihapus dari laporan.',
        confirmText: 'Ya, hapus',
        tone: 'destructive',
    });
    if (!ok) {
        return;
    }
    try {
        await web.delete('/ed-pendeks', { data: { ids: selected.value.map(Number) }, block: true, silent: true });
        toast.success('ED Pendek dihapus.');
        selected.value = [];
        query.fetch();
        refreshReport();
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal menghapus ED Pendek.');
    }
}

const moveOpen = ref(false);
const moveDateValue = ref(todayYmd());
const moveErrors = ref({});

function openMoveDate() {
    if (selected.value.length === 0) {
        toast.warning('Pilih minimal 1 data untuk dipindahkan tanggalnya.');
        return;
    }
    moveDateValue.value = todayYmd();
    moveErrors.value = {};
    moveOpen.value = true;
}

async function saveMoveDate() {
    if (!moveDateValue.value) {
        moveErrors.value = { report_date: ['Tanggal tujuan wajib diisi.'] };
        return;
    }
    try {
        const res = await web.post('/ed-pendeks/move-date', { ids: selected.value.map(Number), report_date: moveDateValue.value }, { block: true, silent: true });
        const updated = res.data?.data?.updated_count ?? selected.value.length;
        toast.success(`${updated} ED Pendek dipindahkan ke ${moveDateValue.value}.`);
        moveOpen.value = false;
        selected.value = [];
        reportDateFilter.value = moveDateValue.value;
        query.setFilters({ report_date: moveDateValue.value });
        refreshReport();
    } catch (e) {
        if (e.response?.status === 422) {
            moveErrors.value = e.response.data?.errors ?? {};
            toast.error(e.response.data?.message ?? 'Periksa kembali tanggal tujuan.');
        } else {
            toast.error(e.response?.data?.message ?? 'Gagal memindahkan tanggal ED Pendek.');
        }
    }
}

function openPrint() {
    if (!reportDateFilter.value) {
        toast.warning('Pilih tanggal laporan dulu untuk mencetak.');
        return;
    }
    window.open(`/ed-pendeks/print?report_date=${reportDateFilter.value}`, '_blank');
}

// Import dari stok: pilih lokasi & produk (select async), lot/ED/qty-nya tampil, centang lot, simpan sebagai snapshot.
const importOpen = ref(false);
const importDate = ref(todayYmd());
const importLocations = ref(['center']);
const importLocationOptions = [
    { label: 'CENTER', value: 'center' },
    { label: 'CIBUBUR', value: 'cbb' },
    { label: 'KARANTINA', value: 'krtn' },
    { label: 'BADSTOCK', value: 'badstock' },
    { label: 'DEMO', value: 'demo' },
];
const importProductOptions = ref([]);
const knownImportProducts = ref(new Map());
const selectedImportProductKey = ref('');
const importLoading = ref(false);
const importDetailLoading = ref(false);
const selectedImportProduct = ref(null);
const importLotKeys = ref([]);
const importErrors = ref({});

const importLotColumns = [
    { key: 'lot', label: 'Lot' },
    { key: 'expiry', label: 'ED' },
    { key: 'quantity', label: 'Qty', align: 'right' },
    { key: 'location', label: 'Lokasi' },
];

const importLots = computed(() => selectedImportProduct.value?.lots ?? []);
const selectedImportLots = computed(() => importLots.value.filter((lot) => importLotKeys.value.map(String).includes(String(lot._key))));

function formatImportEd(lot) {
    if (!lot.expiry_date) {
        return '-';
    }
    return String(lot.expiry_date).slice(0, lot.expiry_is_month_only ? 7 : 10).replaceAll('-', '.');
}

// Batas ED 6 bulan dari tanggal laporan import, sebagai string YYYY-MM-DD.
function importLimitYmd() {
    if (!importDate.value) {
        return '';
    }
    const limit = new Date(`${String(importDate.value).slice(0, 10)}T00:00:00`);
    limit.setMonth(limit.getMonth() + 6);
    return `${limit.getFullYear()}-${String(limit.getMonth() + 1).padStart(2, '0')}-${String(limit.getDate()).padStart(2, '0')}`;
}

// Baris lot ditandai kuning bila ED-nya tidak lebih dari 6 bulan setelah
// tanggal laporan import (termasuk yang sudah lewat); ED kosong/false
// (null dari backend) tidak ditandai.
function importLotRowClass(lot) {
    if (!lot.expiry_date || !importDate.value) {
        return '';
    }
    return String(lot.expiry_date).slice(0, 10) <= importLimitYmd() ? 'bg-yellow-100' : '';
}

function openImport() {
    importDate.value = todayYmd();
    importLocations.value = ['center'];
    importProductOptions.value = [];
    knownImportProducts.value = new Map();
    selectedImportProductKey.value = '';
    selectedImportProduct.value = null;
    importLotKeys.value = [];
    importErrors.value = {};
    clearExpiringLots();
    preloadImportProducts();
    importTab.value = 'stock';
    previousDate.value = '';
    previousRows.value = [];
    previousLoaded.value = false;
    previousKeys.value = [];
    importOpen.value = true;
}

function importProductKey(product) {
    return `${product.odoo_id ?? ''}|${product.code ?? ''}`;
}

// Daftar produk stok dimuat sekali saat modal dibuka / lokasi diganti.
// Mengetik di select produk hanya menyaring data yang sudah ada di client,
// tidak menembak API lagi.
async function preloadImportProducts() {
    importLoading.value = true;
    try {
        const res = await web.get('/ed-pendeks/stock-products', { params: { location: importLocations.value }, block: true, silent: true });
        const body = res.data?.data ?? [];
        knownImportProducts.value = new Map(body.map((p) => [importProductKey(p), p]));
        importProductOptions.value = body.map((p) => ({ label: `[${p.code}] ${p.name}`, value: importProductKey(p) }));
    } catch (e) {
        importProductOptions.value = [];
        knownImportProducts.value = new Map();
        toast.error(e.response?.data?.message ?? 'Gagal memuat data stok.');
    } finally {
        importLoading.value = false;
    }
}

// Detail lot satu produk diambil sekali saat dipilih (onchange) atau tombol Cari diklik.
async function loadImportProductDetail(product) {
    if (!product?.odoo_id) {
        return;
    }
    importDetailLoading.value = true;
    try {
        const res = await web.get('/ed-pendeks/stock-lots', { params: { odoo_id: product.odoo_id, location: importLocations.value }, block: true, silent: true });
        const detail = res.data?.data ?? {};
        selectedImportProduct.value = {
            ...product,
            ...detail,
            lots: (detail.lots ?? []).map((lot, i) => ({ ...lot, _key: String(i) })),
        };
        importLotKeys.value = [];
        if (!detail.lots?.length) {
            toast.warning('Produk ini tidak punya lot stok untuk lokasi terpilih.');
        }
    } catch (e) {
        selectedImportProduct.value = { ...product, lots: [] };
        importLotKeys.value = [];
        toast.error(e.response?.data?.message ?? 'Gagal memuat detail stok produk.');
    } finally {
        importDetailLoading.value = false;
    }
}

function refreshImportDetail() {
    const product = selectedImportProductKey.value
        ? knownImportProducts.value.get(String(selectedImportProductKey.value))
        : null;
    if (!product) {
        toast.warning('Pilih produk dulu.');
        return;
    }
    loadImportProductDetail(product);
}

function clearImportSelection() {
    selectedImportProductKey.value = '';
    selectedImportProduct.value = null;
    importLotKeys.value = [];
}

function onImportLocationsChange(value) {
    importLocations.value = Array.isArray(value) ? value.map(String) : [];
    clearImportSelection();
    clearExpiringLots();
    importProductOptions.value = [];
    knownImportProducts.value = new Map();
    preloadImportProducts();
}

function onImportProductChange(value) {
    selectedImportProductKey.value = value ? String(value) : '';
    const product = value ? knownImportProducts.value.get(String(value)) : null;
    if (!product) {
        selectedImportProduct.value = null;
        importLotKeys.value = [];
        return;
    }
    loadImportProductDetail(product);
}

function selectAllImportLots() {
    importLotKeys.value = importLots.value.map((lot) => lot._key);
}

// Cek stok ED < 6 bulan: semua produk pada lokasi terpilih dengan
// ED <= tanggal laporan + 6 bulan (termasuk sudah expired), qty > 0.
const expiringRows = ref([]);
const expiringLoaded = ref(false);
const expiringLoading = ref(false);
const expiringKeys = ref([]);

const expiringColumns = [
    { key: 'code', label: 'Item', wrap: true, maxWidth: '280px' },
    { key: 'lot', label: 'Lot' },
    { key: 'expiry', label: 'ED' },
    { key: 'quantity', label: 'Qty', align: 'right' },
    { key: 'location', label: 'Lokasi' },
];

const selectedExpiringLots = computed(() => expiringRows.value.filter((lot) => expiringKeys.value.map(String).includes(String(lot._key))));
const expiringItemCount = computed(() => new Set(expiringRows.value.map((row) => row.code)).size);
const expiringCutoffLabel = computed(() => importLimitYmd().replaceAll('-', '.'));

function expiringRowClass(lot) {
    if (!lot.expiry_date || !importDate.value) {
        return '';
    }
    return String(lot.expiry_date).slice(0, 10) <= String(importDate.value).slice(0, 10) ? 'bg-red-100' : 'bg-yellow-100';
}

async function loadExpiringLots() {
    expiringLoading.value = true;
    try {
        const res = await web.get('/ed-pendeks/stock-expiring', {
            params: { location: importLocations.value, report_date: importDate.value || undefined },
            block: true,
            silent: true,
        });
        expiringRows.value = (res.data?.data ?? []).map((lot, i) => ({ ...lot, _key: String(i) }));
        expiringLoaded.value = true;
        expiringKeys.value = [];
        if (expiringRows.value.length === 0) {
            toast.warning('Tidak ada stok dengan ED ≤ 6 bulan pada lokasi terpilih.');
        }
    } catch (e) {
        expiringRows.value = [];
        expiringLoaded.value = false;
        expiringKeys.value = [];
        toast.error(e.response?.data?.message ?? 'Gagal memuat stok ED < 6 bulan.');
    } finally {
        expiringLoading.value = false;
    }
}

function selectAllExpiringLots() {
    expiringKeys.value = expiringRows.value.map((lot) => lot._key);
}

function clearExpiringLots() {
    expiringRows.value = [];
    expiringLoaded.value = false;
    expiringKeys.value = [];
}

function onImportDateChange() {
    clearExpiringLots();
}

async function submitImportItems(items) {
    importErrors.value = {};
    const payload = {
        report_date: importDate.value,
        items,
    };
    try {
        const res = await web.post('/ed-pendeks/import-stock', payload, { block: true, silent: true });
        const body = res.data?.data ?? {};
        const skipped = Number(body.skipped_count ?? 0);
        toast.success(`Import selesai: ${body.imported_count ?? 0} lot masuk${skipped ? `, ${skipped} dilewati (sudah ada)` : ''}.`);
        if (skipped > 0) {
            const names = (body.skipped_items ?? []).slice(0, 3).map((item) => `${item.item_code} lot ${item.lot_number}`).join(', ');
            toast.warning(`Sudah ada di tanggal ${importDate.value}: ${names}${skipped > 3 ? ' dst.' : ''}.`);
        }
        // Modal tetap terbuka agar bisa lanjut import; bersihkan centang yang
        // sudah diproses supaya tidak ter-import dua kali.
        importLotKeys.value = [];
        expiringKeys.value = [];
        previousKeys.value = [];
        reportDateFilter.value = importDate.value;
        query.setFilters({ report_date: importDate.value });
        refreshReport();
    } catch (e) {
        if (e.response?.status === 422) {
            importErrors.value = e.response.data?.errors ?? {};
            toast.error(e.response.data?.message ?? 'Periksa kembali import ED Pendek.');
        } else {
            toast.error(e.response?.data?.message ?? 'Gagal import dari stok.');
        }
    }
}

async function saveImport() {
    const product = selectedImportProduct.value;
    const items = [];

    if (product) {
        items.push(...selectedImportLots.value.map((lot) => ({
            product_id: product.product_id ?? null,
            item_code: product.code ?? '',
            description: product.name ?? '',
            parent_code: '',
            lot_number: lot.lot || '-',
            expiry_date: lot.expiry_date || null,
            expiry_is_month_only: Boolean(lot.expiry_is_month_only),
            qty: Math.round(Number(lot.quantity ?? 0)),
            remark: '',
        })));
    }

    items.push(...selectedExpiringLots.value.map((lot) => ({
        product_id: lot.product_id ?? null,
        item_code: lot.code ?? '',
        description: lot.name ?? '',
        parent_code: '',
        lot_number: lot.lot || '-',
        expiry_date: lot.expiry_date || null,
        expiry_is_month_only: Boolean(lot.expiry_is_month_only),
        qty: Math.round(Number(lot.quantity ?? 0)),
        remark: '',
    })));

    if (items.length === 0) {
        toast.warning('Pilih minimal 1 lot dulu.');
        return;
    }

    await submitImportItems(items);
}

// Tab "Tanggal Sebelumnya": salin baris ED Pendek dari laporan tanggal lain.
const importTab = ref('stock');
const importTabs = computed(() => [
    { value: 'stock', label: 'Dari Stok' },
    { value: 'previous', label: 'Tanggal Sebelumnya', count: previousRows.value.length || undefined },
]);
const previousDate = ref('');
const previousRows = ref([]);
const previousLoaded = ref(false);
const previousLoading = ref(false);
const previousKeys = ref([]);

const previousColumns = [
    { key: 'item_code', label: 'Item' },
    { key: 'description', label: 'Description', wrap: true, maxWidth: '260px' },
    { key: 'lot_number', label: 'Lot / Ed', wrap: true, maxWidth: '200px' },
    { key: 'qty', label: 'Qty', align: 'right' },
    { key: 'parent_code', label: 'Unit Induk' },
    { key: 'remark', label: 'Remark', wrap: true, maxWidth: '160px' },
];

const selectedPreviousRows = computed(() => previousRows.value.filter((row) => previousKeys.value.map(String).includes(String(row.id))));

async function loadPrevious() {
    if (!previousDate.value) {
        toast.warning('Pilih tanggal sumber dulu.');
        return;
    }
    previousLoading.value = true;
    previousKeys.value = [];
    try {
        const res = await web.get('/ed-pendeks/by-date', { params: { report_date: previousDate.value }, block: true, silent: true });
        previousRows.value = res.data?.data ?? [];
        previousLoaded.value = true;
    } catch (e) {
        previousRows.value = [];
        previousLoaded.value = true;
        toast.error(e.response?.data?.message ?? 'Gagal memuat data tanggal sebelumnya.');
    } finally {
        previousLoading.value = false;
    }
}

function selectAllPrevious() {
    previousKeys.value = previousRows.value.map((row) => String(row.id));
}

async function savePreviousImport() {
    if (selectedPreviousRows.value.length === 0) {
        toast.warning('Pilih minimal 1 baris dulu.');
        return;
    }
    await submitImportItems(selectedPreviousRows.value.map((row) => ({
        product_id: row.product_id ?? null,
        item_code: row.item_code ?? '',
        description: row.description ?? '',
        parent_code: row.parent_code ?? '',
        lot_number: row.lot_number ?? '',
        expiry_date: row.expiry_date || null,
        expiry_is_month_only: Boolean(row.expiry_is_month_only),
        qty: Math.max(0, Math.round(Number(row.qty) || 0)),
        remark: row.remark ?? '',
    })));
}

query.fetch();
</script>

<template>
    <AppLayout>
        <PageHeader :title="title">
            <template #actions>
                <Button variant="outline" size="sm" @click="openImport"><Upload /> Import</Button>
                <Button variant="outline" size="sm" @click="openPrint"><Printer /> Cetak</Button>
                <Button variant="outline" size="sm" as="a" :href="reportDateFilter ? `/ed-pendeks/export-excel?report_date=${reportDateFilter}` : undefined" :disabled="!reportDateFilter"><FileSpreadsheet /> Export Excel</Button>
                <Button variant="outline" size="sm" :disabled="selected.length === 0" @click="openMoveDate"><CalendarClock /> Pindah Tanggal{{ selected.length ? ` (${selected.length})` : '' }}</Button>
                <Button variant="destructive" size="sm" :disabled="selected.length === 0" @click="deleteBatch"><Trash2 /> Hapus Terpilih{{ selected.length ? ` (${selected.length})` : '' }}</Button>
                <Button size="sm" @click="openAdd"><Plus /> Tambah</Button>
            </template>
        </PageHeader>
        <div class="space-y-4">
            <TableToolbar
                v-model="searchBox"
                placeholder="Cari kode item, deskripsi, lot, unit induk, remark..."
                @search="onSearch"
            >
                <div class="w-52">
                    <DatePicker v-model="reportDateFilter" placeholder="Tgl laporan..." @change="onReportDateChange" />
                </div>
                <Button :variant="viewMode === 'table' ? 'secondary' : 'outline'" size="sm" @click="setView('table')"><Table /> Tabel</Button>
                <Button :variant="viewMode === 'report' ? 'secondary' : 'outline'" size="sm" @click="setView('report')"><List /> Laporan Statis</Button>
                <Button variant="outline" size="sm" @click="refreshCurrent"><RefreshCw /> Segarkan</Button>
            </TableToolbar>
            <DataTable
                v-if="viewMode === 'table'"
                :columns="columns"
                :rows="query.rows.value"
                :loading="query.loading.value"
                :error="query.error.value"
                :page="query.page.value"
                :total-pages="query.totalPages.value"
                :total="query.total.value"
                :per-page="query.perPage.value"
                :per-page-options="perPageOptions"
                :selected="selected"
                selectable
                clickable
                empty-title="Data ED Pendek tidak ditemukan"
                empty-message="Ubah filter tanggal laporan atau tambah baris lot baru."
                @update:page="query.setPage"
                @update:per-page="query.setPerPage"
                @update:selected="selected = $event"
                @row-click="openEdit"
            >
                <template #cell-report_date="{ row }">{{ formatDate(row.report_date) }}</template>
                <template #cell-item_code="{ row }">
                    <span class="font-medium">{{ row.item_code }}</span>
                    <span v-if="!row.product_id" class="ml-1 text-xs text-muted-foreground">(manual)</span>
                </template>
                <template #cell-description="{ row }">
                    {{ row.description || '-' }}
                    <span v-if="row.parent_code" class="text-muted-foreground">(Dalam Unit {{ row.parent_code }})</span>
                </template>
                <template #cell-lot_number="{ row }">{{ formatEd(row) }}</template>
                <template #cell-qty="{ row }">{{ formatNumber(row.qty) }}</template>
                <template #cell-remark="{ row }">{{ row.remark || '-' }}</template>
                <template #cell-status="{ row }">
                    <StatusBadge v-if="statusOf(row)" :status="statusOf(row).status">{{ statusOf(row).label }}</StatusBadge>
                    <span v-else class="text-muted-foreground">-</span>
                </template>
            </DataTable>
            <div v-else class="space-y-2">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-sm text-muted-foreground">
                        {{ reportRows.length }} baris · {{ reportItemCount }} item<span v-if="reportDateFilter"> · {{ formatDate(reportDateFilter) }}</span>
                    </p>
                    <p class="text-xs text-muted-foreground">Qty bisa langsung diubah — tekan Enter / klik luar untuk menyimpan.</p>
                </div>
                <p v-if="reportLoading" class="rounded-lg border bg-white px-4 py-10 text-center text-sm text-muted-foreground">Memuat laporan...</p>
                <p v-else-if="reportError" class="rounded-lg border bg-white px-4 py-10 text-center text-sm text-destructive">{{ reportError }}</p>
                <p v-else-if="reportRows.length === 0" class="rounded-lg border bg-white px-4 py-10 text-center text-sm text-muted-foreground">Tidak ada data pada tanggal laporan ini.</p>
                <div v-else class="max-h-[70vh] overflow-auto rounded-lg border bg-white">
                    <table class="w-full border-separate border-spacing-0 text-sm">
                        <colgroup>
                            <col style="width: 4%" />
                            <col style="width: 17%" />
                            <col style="width: 28%" />
                            <col style="width: 23%" />
                            <col style="width: 12%" />
                            <col style="width: 16%" />
                        </colgroup>
                        <thead>
                            <tr>
                                <th class="sticky top-0 z-10 border-b border-slate-300 bg-slate-50 px-2 py-2 text-center text-xs font-semibold uppercase tracking-wide text-slate-500">No</th>
                                <th class="sticky top-0 z-10 border-b border-slate-300 bg-slate-50 px-2 py-2 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">Item</th>
                                <th class="sticky top-0 z-10 border-b border-slate-300 bg-slate-50 px-2 py-2 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">Description</th>
                                <th class="sticky top-0 z-10 border-b border-slate-300 bg-slate-50 px-2 py-2 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">Lot / Ed</th>
                                <th class="sticky top-0 z-10 border-b border-slate-300 bg-slate-50 px-2 py-2 text-center text-xs font-semibold uppercase tracking-wide text-slate-500">Qty</th>
                                <th class="sticky top-0 z-10 border-b border-slate-300 bg-slate-50 px-2 py-2 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">Remark</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in reportRows" :key="row.id">
                                <td class="border-b border-slate-200 px-2 py-1.5 text-center align-top">{{ row._isFirst ? row._no : '' }}</td>
                                <td class="border-b border-slate-200 px-2 py-1.5 align-top font-medium">{{ row._isFirst ? row.item_code : '' }}</td>
                                <td class="border-b border-slate-200 px-2 py-1.5 align-top">
                                    <template v-if="row._isFirst">
                                        {{ row.description || '' }}<span v-if="row.parent_code" class="text-red-600">{{ row.description ? ' ' : '' }}(Dalam Unit {{ row.parent_code }})</span>
                                    </template>
                                </td>
                                <td class="border-b border-slate-200 px-2 py-1.5 align-top">{{ formatEd(row) }}</td>
                                <td class="border-b border-slate-200 px-2 py-1 text-center align-top" :class="reportQtyClass(row)">
                                    <Input v-model="row.qty" type="number" min="0" step="1" :disabled="row._savingQty" title="Qty bisa langsung diubah — Enter / klik luar untuk menyimpan" class="mx-auto h-8 w-24 border-transparent bg-transparent text-center shadow-none" @blur="saveReportQty(row)" @keydown.enter.prevent="$event.target.blur()" />
                                </td>
                                <td class="border-b border-slate-200 px-2 py-1.5 align-top" :class="statusOf(row)?.status === 'danger' ? 'font-semibold text-red-600' : ''">{{ reportRemark(row) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <AppModal v-model:open="modalOpen" :title="isEdit ? 'Edit ED Pendek' : 'Tambah ED Pendek'" size="md" persistent>
            <div class="grid gap-3 sm:grid-cols-2">
                <FormField label="Tanggal Laporan" required :error="errors.report_date?.[0]">
                    <DatePicker v-model="form.report_date" placeholder="Pilih tanggal laporan..." />
                </FormField>
                <FormField label="Produk" :error="errors.product_id?.[0]">
                    <SearchableSelect
                        :model-value="form.product_id"
                        :options="productOptions"
                        placeholder="Pilih produk... (ketik kode/nama)"
                        @update:model-value="onProductChange"
                    />
                </FormField>
                <FormField label="Kode Item" required :error="errors.item_code?.[0]">
                    <Input v-model="form.item_code" maxlength="100" placeholder="Mis. GLB.PLU-C10" :readonly="Boolean(form.product_id)" :class="form.product_id ? 'bg-slate-100' : ''" />
                </FormField>
                <FormField label="Kode Unit Induk" :error="errors.parent_code?.[0]">
                    <Input v-model="form.parent_code" maxlength="100" placeholder="Mis. DJO.15-1205" />
                </FormField>
                <FormField label="Description" :error="errors.description?.[0]" class="sm:col-span-2">
                    <Textarea v-model="form.description" rows="2" placeholder="Nama/deskripsi produk..." :readonly="Boolean(form.product_id)" :class="form.product_id ? 'bg-slate-100' : ''" />
                </FormField>
                <FormField label="Lot" required :error="errors.lot_number?.[0]">
                    <Input v-model="form.lot_number" maxlength="100" placeholder="Nomor lot..." />
                </FormField>
                <FormField label="Qty" :error="errors.qty?.[0]">
                    <Input v-model="form.qty" type="number" min="0" step="1" placeholder="0" />
                </FormField>
                <FormField label="Expired (ED)" :error="errors.expiry_date?.[0]">
                    <DatePicker v-model="form.expiry_date" placeholder="Pilih ED..." />
                    <label class="mt-1.5 flex items-center gap-1.5 text-xs text-muted-foreground">
                        <input v-model="form.expiry_is_month_only" type="checkbox" class="size-4 accent-primary" />
                        Hanya bulan (YYYY.MM) — disimpan tanggal terakhir bulan
                    </label>
                </FormField>
                <FormField label="Remark" :error="errors.remark?.[0]">
                    <Textarea v-model="form.remark" rows="2" maxlength="255" placeholder="Mis. On Proses Repack" />
                </FormField>
            </div>
            <template #footer>
                <Button variant="ghost" @click="modalOpen = false">Batal</Button>
                <Button @click="save"><Save /> Simpan</Button>
            </template>
        </AppModal>

        <AppModal v-model:open="moveOpen" title="Pindah Tanggal Laporan" size="md" persistent>
            <div class="space-y-3">
                <p class="text-sm text-muted-foreground">{{ selected.length }} baris terpilih akan dipindahkan ke tanggal laporan baru.</p>
                <FormField label="Tanggal Tujuan" required :error="moveErrors.report_date?.[0]">
                    <DatePicker v-model="moveDateValue" placeholder="Pilih tanggal tujuan..." />
                </FormField>
            </div>
            <template #footer>
                <Button variant="ghost" @click="moveOpen = false">Batal</Button>
                <Button @click="saveMoveDate"><CalendarClock /> Pindahkan</Button>
            </template>
        </AppModal>

        <AppModal v-model:open="importOpen" title="Import ED Pendek" size="xl" persistent>
            <div class="space-y-4">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <ModalTabs v-model="importTab" :tabs="importTabs" />
                    <FormField label="Tanggal Laporan" required :error="importErrors.report_date?.[0]">
                        <DatePicker v-model="importDate" placeholder="Pilih tanggal laporan..." @change="onImportDateChange" />
                    </FormField>
                </div>

                <div v-if="importTab === 'stock'" class="space-y-4">
                    <div class="grid gap-3 sm:grid-cols-[220px_1fr]">
                        <FormField label="Lokasi">
                            <MultiSelect :model-value="importLocations" :options="importLocationOptions" placeholder="Pilih lokasi..." @update:model-value="onImportLocationsChange" />
                        </FormField>
                        <FormField label="Produk dari Stok">
                            <div class="flex gap-2">
                                <div class="min-w-0 flex-1">
                                    <SearchableSelect
                                        :model-value="selectedImportProductKey"
                                        :options="importProductOptions"
                                        :loading="importLoading"
                                        placeholder="Ketik kode/nama produk stok..."
                                        @update:model-value="onImportProductChange"
                                    />
                                </div>
                                <Button variant="outline" :disabled="!selectedImportProductKey || importDetailLoading" @click="refreshImportDetail"><Search /> Cari</Button>
                            </div>
                        </FormField>
                    </div>

                    <div class="space-y-2 rounded-lg border p-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="text-sm text-muted-foreground">
                                Semua lot stok (qty > 0) pada lokasi terpilih dengan ED ≤ 6 bulan dari tanggal laporan{{ expiringCutoffLabel ? ` (≤ ${expiringCutoffLabel})` : '' }}, termasuk yang sudah expired.
                            </p>
                            <div class="flex gap-2">
                                <Button variant="outline" size="sm" :disabled="expiringLoading" @click="loadExpiringLots"><CalendarClock /> Cek ED &lt; 6 Bulan</Button>
                                <Button v-if="expiringRows.length" variant="ghost" size="sm" @click="selectAllExpiringLots">Pilih semua lot</Button>
                            </div>
                        </div>
                        <template v-if="expiringLoaded">
                            <p class="text-sm text-muted-foreground">{{ expiringRows.length }} lot · {{ expiringItemCount }} item</p>
                            <DataTable
                                :columns="expiringColumns"
                                :rows="expiringRows"
                                row-key="_key"
                                :row-class="expiringRowClass"
                                :selected="expiringKeys"
                                selectable
                                :total="expiringRows.length"
                                :total-pages="1"
                                :per-page="Math.max(expiringRows.length, 10)"
                                empty-title="Tidak ada lot ED < 6 bulan"
                                empty-message="Tidak ada stok dengan ED ≤ 6 bulan pada lokasi terpilih."
                                @update:selected="expiringKeys = $event"
                            >
                                <template #cell-code="{ row }">
                                    <span class="font-medium">{{ row.code }}</span>
                                    <span class="ml-1 text-muted-foreground">{{ row.name }}</span>
                                </template>
                                <template #cell-expiry="{ row }">{{ formatImportEd(row) }}</template>
                                <template #cell-quantity="{ row }">
                                    <Input v-model="row.quantity" type="number" min="0" step="1" class="ml-auto h-8 w-24 text-right" />
                                </template>
                            </DataTable>
                        </template>
                    </div>

                    <template v-if="selectedImportProduct">
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-sm">
                                <span class="font-semibold">{{ selectedImportProduct.code }}</span>
                                <span class="ml-2 text-muted-foreground">{{ selectedImportProduct.name }}</span>
                            </p>
                            <Button variant="ghost" size="sm" @click="selectAllImportLots">Pilih semua lot</Button>
                        </div>
                        <DataTable
                            :columns="importLotColumns"
                            :rows="importLots"
                            :loading="importDetailLoading"
                            row-key="_key"
                            :row-class="importLotRowClass"
                            :selected="importLotKeys"
                            selectable
                            :total="importLots.length"
                            :total-pages="1"
                            :per-page="Math.max(importLots.length, 10)"
                            empty-title="Tidak ada lot"
                            empty-message="Produk ini tidak punya lot stok."
                            @update:selected="importLotKeys = $event"
                        >
                            <template #cell-expiry="{ row }">{{ formatImportEd(row) }}</template>
                            <template #cell-quantity="{ row }">
                                <Input v-model="row.quantity" type="number" min="0" step="1" class="ml-auto h-8 w-24 text-right" />
                            </template>
                        </DataTable>
                    </template>
                </div>

                <div v-else class="space-y-4">
                    <div class="flex flex-wrap items-end justify-between gap-3">
                        <FormField label="Tanggal Sumber" required>
                            <DatePicker v-model="previousDate" placeholder="Pilih tanggal sumber..." />
                        </FormField>
                        <div class="flex gap-2">
                            <Button variant="outline" :disabled="previousLoading" @click="loadPrevious"><Search /> Tampilkan</Button>
                            <Button variant="ghost" size="sm" :disabled="previousRows.length === 0" @click="selectAllPrevious">Pilih semua baris</Button>
                        </div>
                    </div>
                    <DataTable
                        v-if="previousRows.length"
                        :columns="previousColumns"
                        :rows="previousRows"
                        :loading="previousLoading"
                        :selected="previousKeys"
                        selectable
                        :total="previousRows.length"
                        :total-pages="1"
                        :per-page="Math.max(previousRows.length, 10)"
                        empty-title="Tidak ada data"
                        empty-message="Tidak ada baris pada tanggal sumber."
                        @update:selected="previousKeys = $event"
                    >
                        <template #cell-lot_number="{ row }">{{ formatEd(row) }}</template>
                        <template #cell-qty="{ row }">
                            <Input v-model="row.qty" type="number" min="0" step="1" class="ml-auto h-8 w-24 text-right" />
                        </template>
                        <template #cell-parent_code="{ row }">{{ row.parent_code || '-' }}</template>
                        <template #cell-remark="{ row }">{{ row.remark || '-' }}</template>
                    </DataTable>
                    <p v-else class="text-sm text-muted-foreground">
                        {{ previousLoading ? 'Memuat data...' : previousLoaded ? 'Tidak ada data pada tanggal sumber.' : 'Pilih tanggal sumber lalu klik Tampilkan.' }}
                    </p>
                </div>
            </div>
            <template #footer>
                <Button variant="ghost" @click="importOpen = false">Batal</Button>
                <Button v-if="importTab === 'stock'" :disabled="selectedImportLots.length === 0 && selectedExpiringLots.length === 0" @click="saveImport"><Upload /> Import Terpilih{{ (selectedImportLots.length + selectedExpiringLots.length) ? ` (${selectedImportLots.length + selectedExpiringLots.length})` : '' }}</Button>
                <Button v-else :disabled="selectedPreviousRows.length === 0" @click="savePreviousImport"><Upload /> Import Terpilih{{ selectedPreviousRows.length ? ` (${selectedPreviousRows.length})` : '' }}</Button>
            </template>
        </AppModal>
    </AppLayout>
</template>
