<script setup>
import { computed, ref } from 'vue';
import { BadgeCheck, Copy, Download, FileArchive, Images, Info, Move, Printer, RefreshCw, Save, Trash2, Upload } from '@lucide/vue';
import AppLayout from '@/components/AppLayout.vue';
import PageHeader from '@/components/PageHeader.vue';
import DataTable from '@/components/DataTable.vue';
import AppModal from '@/components/AppModal.vue';
import TableToolbar from '@/components/TableToolbar.vue';
import FormField from '@/components/FormField.vue';
import LabelPrint from '@/components/LabelPrint.vue';
import MultiSelect from '@/components/MultiSelect.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Textarea from '@/components/ui/Textarea.vue';
import { useClientTable } from '@/composables/useClientTable';
import { useBlock } from '@/composables/useBlock';
import { useConfirm } from '@/composables/useConfirm';
import { useToast } from '@/composables/useToast';
import api from '@/lib/axios';
import { copyRows, copyText, downloadCsv } from '@/lib/export';
import { getSheetMatrix, loadExcelWorkbook } from '@/lib/excel';
import { flattenPackRows } from '@/lib/pack';
import { odooName } from '@/lib/odoo';

const props = defineProps({
    title: { type: String, default: 'Data Product' },
    filters: { type: Object, default: () => ({}) },
});

const toast = useToast();
const { confirm } = useConfirm();
const { withBlock } = useBlock();

const table = useClientTable((p) => api.get('/products', { params: p }), {
    searchKeys: ['code', 'name', 'akl'],
});

const boolOptions = (yes, no) => [
    { label: 'Semua', value: '' },
    { label: yes, value: 'yes' },
    { label: no, value: 'no' },
];
const filterPltbb = ref('');
const filterImage = ref('');
const filterPl = ref('');
const filterSop = ref('');
const searchBox = ref(props.filters.search ?? '');

const pltbbOptions = [
    { label: 'Semua', value: '' },
    { label: 'Ada', value: 'ada' },
    { label: 'Lengkap', value: 'lengkap' },
    { label: 'Tidak ada', value: 'tidak_ada' },
];

const filteredAll = computed(() => {
    let out = table.filtered.value;
    if (filterPltbb.value === 'ada') {
        out = out.filter((r) => r.has_pltbb);
    } else if (filterPltbb.value === 'lengkap') {
        out = out.filter((r) => r.pltbb_complete);
    } else if (filterPltbb.value === 'tidak_ada') {
        out = out.filter((r) => !r.has_pltbb);
    }
    if (filterImage.value === 'yes') {
        out = out.filter((r) => r.has_image);
    } else if (filterImage.value === 'no') {
        out = out.filter((r) => !r.has_image);
    }
    if (filterPl.value === 'yes') {
        out = out.filter((r) => r.has_pl);
    } else if (filterPl.value === 'no') {
        out = out.filter((r) => !r.has_pl);
    }
    if (filterSop.value === 'yes') {
        out = out.filter((r) => r.has_sop);
    } else if (filterSop.value === 'no') {
        out = out.filter((r) => !r.has_sop);
    }
    return out;
});

const totalFiltered = computed(() => filteredAll.value.length);
const pageRows = computed(() => {
    const start = (table.page.value - 1) * table.perPage.value;
    return filteredAll.value.slice(start, start + table.perPage.value);
});
const totalPagesFiltered = computed(() => Math.max(1, Math.ceil(totalFiltered.value / table.perPage.value)));

const activeCount = computed(
    () =>
        (filterPltbb.value ? 1 : 0) +
        (filterImage.value ? 1 : 0) +
        (filterPl.value ? 1 : 0) +
        (filterSop.value ? 1 : 0),
);

function resetFilter() {
    searchBox.value = '';
    table.setSearch('', 0);
    filterPltbb.value = '';
    filterImage.value = '';
    filterPl.value = '';
    filterSop.value = '';
    table.setPage(1);
}

async function load() {
    await withBlock(() => table.fetch());
}

const ALL_COLUMNS = [
    { key: 'code', label: 'Kode', mono: true },
    { key: 'name', label: 'Nama' },
    { key: 'akl', label: 'AKL', mono: true },
    { key: 'akl_exp', label: 'AKL Exp', mono: true },
    { key: 'pltbb_display', label: 'PLTBB' },
    { key: 'images_count', label: 'Img', align: 'center' },
    { key: 'packs_count', label: 'PL', align: 'center' },
    { key: 'has_sop', label: 'SOP', align: 'center' },
];

const HIDDEN_DEFAULT = ['pltbb_display', 'images_count', 'packs_count', 'has_sop'];

const visibleCols = ref(ALL_COLUMNS.map((c) => c.key).filter((k) => !HIDDEN_DEFAULT.includes(k)));

const columns = computed(() => ALL_COLUMNS.filter((c) => visibleCols.value.includes(c.key)));

const columnOptions = computed(() => ALL_COLUMNS.map((c) => ({ label: c.label, value: c.key })));

const perPageOptions = [10, 25, 50, 100];

const mainExportRows = computed(() =>
    filteredAll.value.map((r) => ({
        code: r.code ?? '',
        name: r.name ?? '',
        akl: r.akl ?? '',
        akl_exp: r.akl_exp ?? '',
        pltbb: r.pltbb_display ?? '',
        images: r.images_count ?? 0,
        pl: r.packs_count ?? 0,
        sop: r.has_sop ? 'Ada' : '-',
    })),
);

function copyRow(row) {
    copyText(`${row.code ?? ''}\t${row.name ?? ''}`, 'Kode + nama disalin.');
}

function isExpired(date) {
    if (!date) {
        return false;
    }
    return new Date(date) < new Date(new Date().toDateString());
}

async function syncProduct() {
    await withBlock(async () => {
        try {
            const res = await api.post('/product-sync', {}, { block: true });
            const payload = res.data?.data ?? {};
            const changes = Array.isArray(payload.changes) ? payload.changes : [];
            syncChanges.value = changes;
            syncMissing.value = Array.isArray(payload.missing) ? payload.missing : [];
            syncSummary.value = payload.summary ?? null;
            if (syncChanges.value.length === 0 && syncMissing.value.length === 0) {
                toast.info('Tidak ada perbedaan. Data sudah sinkron.');
                return;
            }
            if (syncChanges.value.length === 0) {
                toast.info('Tidak ada yang perlu diterapkan. Data sudah sinkron.');
            }
            syncSelected.value = syncChanges.value.map((c) => String(c.code));
            syncPage.value = 1;
            syncSearch.value = '';
            syncPreviewOpen.value = true;
        } catch (e) {
            toast.error(e.response?.data?.message ?? 'Gagal menyinkron product.');
        }
    });
}

function selectAllSync() {
    syncSelected.value = filteredSyncChanges.value.map((c) => String(c.code));
}

function clearSync() {
    syncSelected.value = [];
}

async function applySync() {
    if (syncSelected.value.length === 0) {
        toast.warning('Pilih minimal 1 product untuk diterapkan.');
        return;
    }
    const ok = await confirm({
        title: 'Terapkan sync?',
        message: `Terapkan ${syncSelected.value.length} dari ${syncChanges.value.length} perubahan ke database?`,
        confirmText: 'Ya, terapkan',
    });
    if (!ok) {
        return;
    }
    syncApplying.value = true;
    await withBlock(async () => {
        try {
            const res = await api.post('/product-sync/apply', { codes: syncSelected.value }, { block: true });
            const applied = res.data?.data?.applied_count ?? syncSelected.value.length;
            const skipped = res.data?.data?.skipped_count ?? 0;
            toast.success(skipped > 0 ? `Diterapkan ${applied} product, ${skipped} dilewati (tidak ada di Odoo).` : `Berhasil menerapkan ${applied} product.`);
            syncPreviewOpen.value = false;
            await table.fetch();
        } catch (e) {
            toast.error(e.response?.data?.message ?? 'Gagal menerapkan sync.');
        } finally {
            syncApplying.value = false;
        }
    });
}

// State modal preview sync (human in the loop)
const syncPreviewOpen = ref(false);
const syncChanges = ref([]);
const syncMissing = ref([]);
const syncSummary = ref(null);
const syncSelected = ref([]);
const syncSearch = ref('');
const syncPage = ref(1);
const syncPerPage = ref(10);
const syncApplying = ref(false);

const syncColumns = [
    { key: 'status', label: 'Status' },
    { key: 'code', label: 'Kode', mono: true },
    { key: 'name', label: 'Nama', wrap: true },
    { key: 'akl', label: 'AKL', mono: true },
    { key: 'akl_exp', label: 'AKL Exp', mono: true },
    { key: 'desc', label: 'Deskripsi', wrap: true },
];

const syncTitle = computed(() => {
    const s = syncSummary.value;
    if (!s) {
        return 'Konfirmasi Sync Product';
    }
    return `Konfirmasi Sync (${s.new ?? 0} baru, ${s.changed ?? 0} berubah)`;
});

const filteredSyncChanges = computed(() => {
    const q = syncSearch.value.trim().toLowerCase();
    if (!q) {
        return syncChanges.value;
    }
    return syncChanges.value.filter((c) =>
        String(c.code ?? '').toLowerCase().includes(q)
        || String(c.new?.name ?? '').toLowerCase().includes(q),
    );
});

const syncTotalPages = computed(() => Math.max(1, Math.ceil(filteredSyncChanges.value.length / syncPerPage.value)));

const pagedSyncChanges = computed(() => {
    const start = (syncPage.value - 1) * syncPerPage.value;
    return filteredSyncChanges.value.slice(start, start + syncPerPage.value);
});

function isFieldChanged(row, field) {
    if (row.status === 'new') {
        return true;
    }
    return (row.changed_fields ?? []).includes(field);
}

function shortText(v, n = 80) {
    if (v === null || v === undefined || v === '') {
        return '-';
    }
    const s = String(v);
    return s.length > n ? `${s.slice(0, n)}...` : s;
}

// AKL lokal: upload file -> cocokkan client-side vs tabel DB -> simpan yang dicentang.
// Kolom file: code | desc | akl | akl_exp. Desc diabaikan (info saja), match by code.
const aklOpen = ref(false);
const aklFileRows = ref([]);
const aklSkipped = ref([]);
const aklSelected = ref([]);
const aklSearch = ref('');
const aklPage = ref(1);
const aklPerPage = ref(10);
const aklApplying = ref(false);
const aklChecking = ref(false);
const aklFileName = ref('');
const aklFileInput = ref(null);
const aklDragging = ref(false);

const aklColumns = [
    { key: 'status', label: 'Status' },
    { key: 'code', label: 'Kode', mono: true },
    { key: 'akl', label: 'AKL', mono: true },
    { key: 'akl_exp', label: 'AKL Exp', mono: true },
    { key: 'desc', label: 'Desc File', wrap: true },
];

const aklDbMap = computed(() => {
    const map = new Map();
    for (const r of table.allRows.value ?? []) {
        if (r?.code) {
            map.set(String(r.code), r);
        }
    }
    return map;
});

function aklNorm(v) {
    if (v === null || v === undefined || v === false) {
        return null;
    }
    const s = String(v).trim();
    return s === '' ? null : s;
}

function aklNormDate(v) {
    if (v === null || v === undefined || v === false) {
        return null;
    }
    if (v instanceof Date && !Number.isNaN(v.getTime())) {
        const m = String(v.getMonth() + 1).padStart(2, '0');
        const d = String(v.getDate()).padStart(2, '0');
        return `${v.getFullYear()}-${m}-${d}`;
    }
    const s = String(v).trim();
    if (!s) {
        return null;
    }
    const ymd = s.match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (ymd) {
        return `${ymd[1]}-${ymd[2]}-${ymd[3]}`;
    }
    const dmy = s.match(/^(\d{1,2})[/-](\d{1,2})[/-](\d{4})/);
    if (dmy) {
        const dd = String(dmy[1]).padStart(2, '0');
        const mm = String(dmy[2]).padStart(2, '0');
        return `${dmy[3]}-${mm}-${dd}`;
    }
    return s;
}

const aklMatched = computed(() => aklFileRows.value.map((f) => {
    const db = aklDbMap.value.get(String(f.code)) ?? null;
    if (!db) {
        return { ...f, status: 'not_found', changed_fields: [], db: null };
    }
    const changed = [];
    if (aklNorm(db.akl) !== aklNorm(f.akl)) {
        changed.push('akl');
    }
    if (aklNorm(db.akl_exp) !== aklNorm(f.akl_exp)) {
        changed.push('akl_exp');
    }
    return { ...f, status: changed.length ? 'different' : 'same', changed_fields: changed, db: { code: db.code, name: db.name, akl: db.akl, akl_exp: db.akl_exp } };
}));

const aklSummary = computed(() => ({
    total: aklMatched.value.length,
    different: aklMatched.value.filter((r) => r.status === 'different').length,
    same: aklMatched.value.filter((r) => r.status === 'same').length,
    not_found: aklMatched.value.filter((r) => r.status === 'not_found').length,
}));

const aklTitle = computed(() => `Cocokkan AKL Lokal (${aklSummary.value.different ?? 0} beda)`);

const filteredAkl = computed(() => {
    const q = aklSearch.value.trim().toLowerCase();
    if (!q) {
        return aklMatched.value;
    }
    return aklMatched.value.filter((r) =>
        String(r.code ?? '').toLowerCase().includes(q)
        || String(r.akl ?? '').toLowerCase().includes(q),
    );
});

const aklTotalPages = computed(() => Math.max(1, Math.ceil(filteredAkl.value.length / aklPerPage.value)));

const pagedAkl = computed(() => {
    const start = (aklPage.value - 1) * aklPerPage.value;
    return filteredAkl.value.slice(start, start + aklPerPage.value);
});

function aklDownloadTemplate() {
    downloadCsv('template_akl', [
        { code: 'BRG001', desc: 'Contoh barang', akl: 'AKL 12345678', akl_exp: '2027-12-31' },
        { code: 'BRG002', desc: 'Contoh barang 2', akl: '', akl_exp: '' },
    ], ['code', 'desc', 'akl', 'akl_exp']);
}

function aklParseMatrix(matrix) {
    const map = new Map();
    const bad = [];
    matrix.forEach((r, idx) => {
        const cells = Array.isArray(r) ? r : [];
        const c0 = String(cells[0] ?? '').trim();
        if (idx === 0 && /kode|code/i.test(c0)) {
            return;
        }
        if (cells.every((v) => v === null || v === undefined || String(v).trim() === '')) {
            return;
        }
        const code = String(cells[0] ?? '').trim();
        if (!code) {
            bad.push(`Baris ${idx + 1}: kode wajib diisi.`);
            return;
        }
        map.set(code, {
            code,
            desc: cells[1] === null || cells[1] === undefined ? null : String(cells[1]).trim() || null,
            akl: cells[2] === null || cells[2] === undefined ? null : String(cells[2]).trim() || null,
            akl_exp: aklNormDate(cells[3] ?? null),
        });
    });
    return { out: [...map.values()], bad };
}

async function aklParseFile(file) {
    await withBlock(async () => {
        try {
            const lower = file.name.toLowerCase();
            let matrix = [];
            if (lower.endsWith('.xlsx')) {
                const buf = await file.arrayBuffer();
                const wb = await loadExcelWorkbook(buf);
                matrix = await getSheetMatrix(wb, 0);
            } else if (lower.endsWith('.csv') || lower.endsWith('.txt')) {
                const text = await file.text();
                if (!text.trim()) {
                    toast.error('File kosong: tidak ada data untuk dicocokkan.');
                    return;
                }
                matrix = text.split(/\r?\n/).map((line) => line.split(/[\t;,]/));
            } else {
                toast.error('Format tidak didukung. Pakai .xlsx atau .csv.');
                return;
            }
            if (!matrix.length) {
                toast.error('File kosong: tidak ada data untuk dicocokkan.');
                return;
            }
            const { out, bad } = aklParseMatrix(matrix);
            aklFileRows.value = out;
            aklSkipped.value = bad;
            aklSelected.value = aklMatched.value.filter((r) => r.status === 'different' && (r.akl != null || r.akl_exp != null)).map((r) => String(r.code));
            aklPage.value = 1;
            aklSearch.value = '';
            if (!out.length) {
                toast.error(`Tidak ada data valid. ${bad.length} baris dilewati.`);
            } else if (bad.length) {
                toast.warning(`${out.length} baris dimuat, ${bad.length} dilewati.`);
            } else {
                toast.success(`${out.length} baris dimuat dari file.`);
            }
        } catch {
            toast.error('Gagal membaca file. Pakai .xlsx / .csv.');
        }
    });
}

function aklPickFile(file) {
    if (!file) {
        return;
    }
    const lower = file.name.toLowerCase();
    if (!lower.endsWith('.xlsx') && !lower.endsWith('.csv') && !lower.endsWith('.txt')) {
        toast.error('Format tidak didukung. Pakai .xlsx atau .csv.');
        return;
    }
    if (file.size > 10 * 1024 * 1024) {
        toast.error('Ukuran file maksimal 10MB.');
        return;
    }
    aklFileName.value = file.name;
    aklParseFile(file);
}

function aklSelectDifferent() {
    aklSelected.value = aklMatched.value.filter((r) => r.status === 'different' && (r.akl != null || r.akl_exp != null)).map((r) => String(r.code));
}

function aklRemoveRow(row) {
    const code = String(row?.code ?? '');
    aklFileRows.value = aklFileRows.value.filter((r) => String(r.code) !== code);
    aklSelected.value = aklSelected.value.filter((c) => String(c) !== code);
}

function aklClear() {
    aklFileRows.value = [];
    aklSkipped.value = [];
    aklSelected.value = [];
    aklFileName.value = '';
    aklSearch.value = '';
    aklPage.value = 1;
    if (aklFileInput.value) {
        aklFileInput.value.value = '';
    }
}

async function aklCheckIzinEdar() {
    if (!aklFileRows.value.length) {
        toast.warning('Upload file dulu sebelum cek ke Izin Edar.');
        return;
    }
    aklChecking.value = true;
    await withBlock(async () => {
        try {
            const res = await api.post('/product-akl/check-izin-edar', {
                items: aklFileRows.value.map((r) => ({ code: r.code, akl: r.akl, akl_exp: r.akl_exp })),
            }, { block: true });
            const results = res.data?.data?.results ?? [];
            const byCode = new Map(results.map((r) => [String(r.code), r]));
            let newer = 0;
            let same = 0;
            let older = 0;
            let missing = 0;
            const newlySelected = new Set(aklSelected.value.map(String));
            aklFileRows.value = aklFileRows.value.map((f) => {
                const r = byCode.get(String(f.code));
                if (!r) {
                    return f;
                }
                const out = { ...f, izin_exp: r.izin_exp_max ?? null, izin_newer: !!r.should_update, izin_state: 'none' };
                if (r.izin_exp_max == null) {
                    missing++;
                    return out;
                }
                if (r.should_update) {
                    newer++;
                    out.izin_state = 'newer';
                    out.akl_exp = r.izin_exp_max;
                    // Jangan biarkan apply mengosongkan AKL: isi dari nomor yang dipakai lookup.
                    if ((out.akl == null || out.akl === '') && r.akl_used) {
                        out.akl = r.akl_used;
                    }
                    if (out.akl != null || out.akl_exp != null) {
                        newlySelected.add(String(f.code));
                    }
                } else if ((r.file_exp ?? null) === r.izin_exp_max) {
                    same++;
                    out.izin_state = 'same';
                } else {
                    older++;
                    out.izin_state = 'older';
                }
                return out;
            });
            aklSelected.value = [...newlySelected];
            toast.success(`${newer} exp diperbarui ke yang terbaru dari Izin Edar, ${same} sudah sama, ${older} dibiarkan (izin lebih lama), ${missing} tidak ketemu.`);
        } catch (e) {
            toast.error(e.response?.data?.message ?? 'Gagal cek ke Izin Edar.');
        } finally {
            aklChecking.value = false;
        }
    });
}

async function aklApplySelected() {
    const targets = aklMatched.value.filter((r) => r.status === 'different' && aklSelected.value.map(String).includes(String(r.code)));
    if (!targets.length) {
        toast.warning('Pilih minimal 1 baris yang beda untuk diterapkan.');
        return;
    }
    const ok = await confirm({
        title: 'Terapkan AKL?',
        message: `Update AKL + AKL Exp untuk ${targets.length} product dari file lokal? Desc diabaikan.`,
        confirmText: 'Ya, terapkan',
    });
    if (!ok) {
        return;
    }
    aklApplying.value = true;
    await withBlock(async () => {
        try {
            const res = await api.post('/product-akl/apply', {
                items: targets.map((r) => ({ code: r.code, akl: r.akl, akl_exp: r.akl_exp })),
            }, { block: true });
            const applied = res.data?.data?.applied_count ?? targets.length;
            const skipped = res.data?.data?.skipped_count ?? 0;
            toast.success(skipped > 0 ? `Diterapkan ${applied} product, ${skipped} dilewati (kode tidak ada).` : `Berhasil menerapkan ${applied} product.`);
            aklOpen.value = false;
            aklClear();
            await table.fetch();
        } catch (e) {
            toast.error(e.response?.data?.message ?? 'Gagal menerapkan AKL.');
        } finally {
            aklApplying.value = false;
        }
    });
}

// Detail modal
const detailOpen = ref(false);
const detail = ref(null);
const activeRow = ref(null);
const activeTab = ref('sop');
const labelQty = ref(1);

const labelItems = computed(() => [{
    code: detail.value?.code ?? activeRow.value?.code ?? '',
    name: detail.value?.name ?? activeRow.value?.name ?? '',
    qty: labelQty.value,
}]);
const labelTitle = computed(() => `Label ${detail.value?.code ?? activeRow.value?.code ?? ''}`);

async function openDetail(row) {
    activeRow.value = row;
    detail.value = null;
    detailOpen.value = false;
    activeTab.value = 'sop';
    labelQty.value = 1;
    try {
        const res = await api.get(`/products/${row.id}`, { block: true, silent: true });
        detail.value = res.data?.data ?? res.data;
        detailOpen.value = true;
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal memuat detail product.');
    }
}

function downloadZip() {
    const id = detail.value?.id ?? activeRow.value?.id;
    if (!id) {
        return;
    }
    window.open(`/api/products/${id}/download-zip`, '_blank');
}

function printSop() {
    const id = detail.value?.sop?.id;
    if (id) {
        window.open(`/sops/${id}/print`, '_blank');
    }
}

function printPl(packId) {
    window.open(`/packs/${packId}/print`, '_blank');
}

function printCombined(packId) {
    window.open(`/packs/${packId}/print-combined`, '_blank');
}

function printCollage() {
    const id = detail.value?.id ?? activeRow.value?.id;
    if (id) {
        window.open(`/product_images/${id}/collage`, '_blank');
    }
}

// Move modal
const moveOpen = ref(false);
const moveRows = ref([]);
const moveLoading = ref(false);
const moveTable = useClientTable(null, { searchKeys: ['reference', 'location', 'destination', 'lot', 'customer'] });

async function openMove(row) {
    activeRow.value = row;
    moveOpen.value = true;
    moveTable.setRows([]);
    moveLoading.value = true;
    await withBlock(async () => {
        try {
            const res = await api.get(`/products/${row.id}/move`, { block: true, silent: true });
            const body = res.data?.data ?? res.data ?? [];
            const mapped = (Array.isArray(body) ? body : []).map((m) => ({
                reference: m.reference ?? '-',
                location: odooName(m.location_id),
                destination: odooName(m.location_dest_id),
                date: m.date ?? '-',
                lot: odooName(m.lot_id),
                qty: m.qty_done ?? m.quantity_done ?? 0,
                doc: m.x_studio_no_so ?? '-',
                customer: m.x_studio_customer ?? '-',
            }));
            moveTable.setRows(mapped);
            if (mapped.length === 0) {
                toast.info('Tidak ada data move.');
            }
        } catch (e) {
            moveTable.setRows([]);
            moveTable.error.value = e.response?.data?.message ?? 'Gagal memuat move.';
            toast.error(moveTable.error.value);
        } finally {
            moveLoading.value = false;
        }
    });
}

const moveSearchBox = ref('');
function onMoveSearch(e) {
    moveSearchBox.value = e.target.value;
    moveTable.setSearch(e.target.value);
}

const moveColumns = [
    { key: 'reference', label: 'No DO', mono: true },
    { key: 'location', label: 'From' },
    { key: 'destination', label: 'Destination' },
    { key: 'date', label: 'Date' },
    { key: 'lot', label: 'Lot/SN' },
    { key: 'qty', label: 'Qty', align: 'center' },
    { key: 'doc', label: 'Doc' },
    { key: 'customer', label: 'Customer' },
];

const moveExportRows = computed(() =>
    moveTable.filtered.value.map((r) => ({
        reference: r.reference,
        from: r.location,
        destination: r.destination,
        date: r.date,
        lot: r.lot,
        qty: r.qty,
        doc: r.doc,
        customer: r.customer,
    })),
);

load();
</script>

<template>
    <AppLayout>
        <PageHeader :title="title">
            <template #actions>
                <Button variant="outline" size="sm" @click="copyRows(mainExportRows, ['code', 'name', 'akl', 'akl_exp', 'pltbb', 'images', 'pl', 'sop'], 'product')"><Copy /> Salin</Button>
                <Button variant="outline" size="sm" @click="downloadCsv('product', mainExportRows, ['code', 'name', 'akl', 'akl_exp', 'pltbb', 'images', 'pl', 'sop'])"><Download /> CSV</Button>
                <Button variant="outline" size="sm" @click="aklOpen = true"><Upload /> AKL Lokal</Button>
                <Button variant="destructive" size="sm" @click="syncProduct"><RefreshCw /> Sync</Button>
            </template>
        </PageHeader>
        <TableToolbar v-model="searchBox" placeholder="Cari kode, nama, AKL..." :active-count="activeCount" @search="table.setSearch" @reset="resetFilter">
            <Button variant="outline" size="sm" @click="load"><RefreshCw /> Segarkan</Button>
            <template #filters>
                <FormField label="PLTBB">
                    <SearchableSelect v-model="filterPltbb" :options="pltbbOptions" placeholder="Semua" />
                </FormField>
                <FormField label="Image">
                    <SearchableSelect v-model="filterImage" :options="boolOptions('Ada', 'Tidak ada')" placeholder="Semua" />
                </FormField>
                <FormField label="Packing List">
                    <SearchableSelect v-model="filterPl" :options="boolOptions('Ada', 'Tidak ada')" placeholder="Semua" />
                </FormField>
                <FormField label="SOP">
                    <SearchableSelect v-model="filterSop" :options="boolOptions('Ada', 'Tidak ada')" placeholder="Semua" />
                </FormField>
                <FormField label="Kolom tampil" :hint="`${visibleCols.length} dari ${ALL_COLUMNS.length} kolom tampil`">
                    <MultiSelect v-model="visibleCols" :options="columnOptions" placeholder="Kolom tampil" />
                </FormField>
            </template>
        </TableToolbar>
        <DataTable
            :columns="columns"
            :rows="pageRows"
            :loading="table.loading.value"
            :error="table.error.value"
            :page="table.page.value"
            :total-pages="totalPagesFiltered"
            :total="totalFiltered"
            :per-page="table.perPage.value"
            :per-page-options="perPageOptions"
            sortable
            empty-title="Product tidak ditemukan"
            empty-message="Ubah kata kunci atau filter."
            @update:page="table.setPage"
            @update:per-page="table.setPerPage"
            @sort="table.toggleSort"
        >
            <template #cell-code="{ row }"><b>{{ row.code ?? '-' }}</b></template>
            <template #cell-name="{ row }">{{ row.name ?? '-' }}</template>
            <template #cell-akl="{ row }">{{ row.akl ?? '-' }}</template>
            <template #cell-akl_exp="{ row }">
                <span v-if="!row.akl_exp">-</span>
                <span v-else class="inline-flex items-center rounded-md border px-2 py-0.5 font-mono text-xs" :class="isExpired(row.akl_exp) ? 'border-red-200 bg-red-50 text-red-700' : 'border-emerald-200 bg-emerald-50 text-emerald-700'">{{ row.akl_exp }}</span>
            </template>
            <template #cell-pltbb_display="{ row }">
                <span class="inline-flex items-center rounded-md border px-2 py-0.5 text-xs" :class="!row.has_pltbb ? 'border-slate-200 bg-slate-50 text-slate-500' : row.pltbb_complete ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700'">{{ row.pltbb_display ?? '-' }}</span>
            </template>
            <template #cell-images_count="{ row }">
                <span class="inline-flex min-w-8 items-center justify-center rounded-md px-2 py-0.5 text-xs font-semibold" :class="Number(row.images_count ?? 0) > 0 ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-400'">{{ row.images_count ?? 0 }}</span>
            </template>
            <template #cell-packs_count="{ row }">
                <span class="inline-flex min-w-8 items-center justify-center rounded-md px-2 py-0.5 text-xs font-semibold" :class="Number(row.packs_count ?? 0) > 0 ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-400'">{{ row.packs_count ?? 0 }}</span>
            </template>
            <template #cell-has_sop="{ row }">
                <span class="inline-flex items-center rounded-md border px-2 py-0.5 text-xs" :class="row.has_sop ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-slate-200 bg-slate-50 text-slate-400'">{{ row.has_sop ? 'Ada' : '-' }}</span>
            </template>
            <template #actions="{ row }">
                <div class="flex justify-end gap-1">
                    <Button variant="outline" size="sm" title="Detail" @click="openDetail(row)"><Info /></Button>
                    <Button variant="outline" size="sm" title="Move" @click="openMove(row)"><Move /></Button>
                    <Button variant="outline" size="sm" title="Salin kode + nama" @click="copyRow(row)"><Copy /></Button>
                </div>
            </template>
        </DataTable>

        <AppModal v-model:open="detailOpen" :title="`${detail?.code ?? activeRow?.code ?? ''} — ${detail?.name ?? activeRow?.name ?? 'Detail Product'}`" size="2xl">
            <div class="space-y-3">
                <p class="text-sm italic text-slate-600">{{ detail?.desc ?? activeRow?.desc ?? '-' }}</p>
                <div class="flex flex-wrap items-center gap-2">
                    <Button variant="outline" size="sm" @click="downloadZip"><FileArchive /> Unduh ZIP</Button>
                    <Button variant="outline" size="sm" :disabled="!detail?.sop" @click="printSop"><Printer /> Print SOP</Button>
                    <Button variant="outline" size="sm" :disabled="!(detail?.images?.length > 0)" @click="printCollage"><Images /> Collage</Button>
                    <div class="flex items-center gap-1.5">
                        <label class="text-xs text-muted-foreground" title="Jumlah label yang dicetak">Jumlah</label>
                        <Input v-model="labelQty" type="number" min="0" max="1000" class="h-8 w-16 px-2 text-xs" />
                        <LabelPrint :items="labelItems" :title="labelTitle" />
                    </div>
                </div>
                <div class="flex gap-2 border-b text-sm">
                    <button v-for="t in [['sop', 'SOP QC'], ['pl', 'Packing List'], ['images', 'Images'], ['pltbb', 'PLTBB']]" :key="t[0]" class="px-3 py-2" :class="activeTab === t[0] ? 'border-b-2 border-slate-900 font-semibold' : 'text-slate-500'" @click="activeTab = t[0]">{{ t[1] }}</button>
                </div>
                <div v-if="activeTab === 'sop'">
                    <p class="mb-2 text-sm"><b>Target:</b> {{ detail?.sop?.target ?? '-' }}</p>
                    <ol v-if="detail?.sop?.items?.length" class="list-decimal space-y-1 pl-5 text-sm">
                        <li v-for="(it, i) in detail.sop.items" :key="i">{{ it.item ?? it }}</li>
                    </ol>
                    <p v-else class="text-sm text-slate-500">Tidak ada item SOP.</p>
                </div>
                <div v-if="activeTab === 'pl'" class="space-y-3">
                    <div v-if="!detail?.packs?.length" class="text-sm text-slate-500">Tidak ada packing list.</div>
                    <div v-for="(pack, pi) in detail?.packs ?? []" :key="pack.id ?? pi" class="overflow-hidden rounded-lg border">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b bg-slate-50 px-3 py-2">
                            <div class="min-w-0">
                                <b class="block truncate text-sm">Pack {{ pi + 1 }}: {{ pack.name ?? '-' }}</b>
                                <p v-if="pack.desc || pack.vendor?.name || pack.vendor_desc" class="truncate text-xs text-slate-500">{{ pack.desc ?? '' }}{{ pack.vendor?.name ? ` — ${pack.vendor.name}` : '' }}{{ pack.vendor_desc ? ` (${pack.vendor_desc})` : '' }}</p>
                            </div>
                            <div class="flex gap-1">
                                <Button variant="outline" size="sm" @click="printPl(pack.id)"><Printer /> Print</Button>
                                <Button variant="outline" size="sm" :disabled="!detail?.sop" @click="printCombined(pack.id)"><Printer /> Combined</Button>
                            </div>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="border-b bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                                        <th class="w-12 px-3 py-2 text-center">No</th>
                                        <th class="px-3 py-2">Item</th>
                                        <th class="w-28 px-3 py-2 text-center">Qty</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="(r, i) in flattenPackRows(pack)" :key="`${pack.id ?? pi}-${i}`" class="border-b last:border-0">
                                        <td class="px-3 py-1.5 text-center text-slate-500">{{ r.display_no || '' }}</td>
                                        <td class="px-3 py-1.5" :class="{ 'font-semibold': r.is_group && r.level === 0 }"><span :style="{ paddingLeft: `${r.level * 20}px` }" :class="{ 'font-semibold': r.is_group }">{{ r.item }}</span></td>
                                        <td class="px-3 py-1.5 text-center">{{ r.is_group && r.level === 0 ? '' : (r.qty ?? '') }}</td>
                                    </tr>
                                    <tr v-if="!flattenPackRows(pack).length">
                                        <td colspan="3" class="px-3 py-2 text-center text-sm text-slate-500">Tidak ada item.</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div v-if="activeTab === 'images'">
                    <div v-if="!detail?.images?.length" class="text-sm text-slate-500">Tidak ada image.</div>
                    <div v-else class="grid grid-cols-3 gap-2 sm:grid-cols-4">
                        <a v-for="(img, i) in detail.images" :key="i" :href="img.url ?? img.name" target="_blank" class="overflow-hidden rounded-lg border">
                            <img :src="img.url ?? img.name" :alt="img.name ?? detail.code" class="h-24 w-full object-cover" loading="lazy" />
                        </a>
                    </div>
                </div>
                <div v-if="activeTab === 'pltbb'" class="text-sm">
                    <p class="mb-2">
                        <span class="inline-flex items-center rounded-md border px-2 py-0.5 text-xs" :class="detail?.pltbb?.is_complete ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-red-200 bg-red-50 text-red-700'">{{ detail?.pltbb?.is_complete ? 'Complete' : 'Not Complete' }}</span>
                    </p>
                    <ul class="space-y-1">
                        <li><b>P:</b> {{ detail?.pltbb?.p ?? '-' }}</li>
                        <li><b>L:</b> {{ detail?.pltbb?.l ?? '-' }}</li>
                        <li><b>T:</b> {{ detail?.pltbb?.t ?? '-' }}</li>
                        <li><b>B:</b> {{ detail?.pltbb?.b ?? '-' }}</li>
                        <li><b>Note:</b> {{ detail?.pltbb?.note ?? '-' }}</li>
                    </ul>
                </div>
            </div>
            <template #footer>
                <Button variant="ghost" @click="detailOpen = false">Tutup</Button>
            </template>
        </AppModal>

        <AppModal v-model:open="moveOpen" :title="`Move: ${activeRow?.code ?? ''}`" size="2xl">
            <div class="mb-2 flex flex-wrap items-center gap-2">
                <Input :model-value="moveSearchBox" type="search" placeholder="Cari DO / lot / customer..." class="max-w-xs" @input="onMoveSearch" />
                <Button variant="outline" size="sm" @click="copyRows(moveExportRows, ['reference', 'from', 'destination', 'date', 'lot', 'qty', 'doc', 'customer'], 'move')"><Copy /> Salin</Button>
            </div>
            <DataTable
                :columns="moveColumns"
                :rows="moveTable.rows.value"
                :loading="moveLoading"
                :error="moveTable.error.value"
                :page="moveTable.page.value"
                :total-pages="moveTable.totalPages.value"
                :total="moveTable.total.value"
                :per-page="moveTable.perPage.value"
                sortable
                empty-title="Tidak ada data move"
                @update:page="moveTable.setPage"
                @update:per-page="moveTable.setPerPage"
                @sort="moveTable.toggleSort"
            />
            <div class="mt-3 grid gap-3 md:grid-cols-2">
                <FormField label="Ringkasan Lot">
                    <Textarea :model-value="moveTable.filtered.value.map((m) => `${m.lot} = ${m.qty} ea`).join(', ')" rows="2" readonly />
                </FormField>
                <FormField label="Keterangan">
                    <Textarea :model-value="`Total ${moveTable.filtered.value.length} move`" rows="2" readonly />
                </FormField>
            </div>
        </AppModal>

        <AppModal v-model:open="syncPreviewOpen" :title="syncTitle" size="2xl" persistent>
            <div class="space-y-3">
                <div v-if="syncSummary" class="flex flex-wrap gap-2 text-xs">
                    <span class="inline-flex items-center rounded-md border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-emerald-700">Baru: {{ syncSummary.new ?? 0 }}</span>
                    <span class="inline-flex items-center rounded-md border border-amber-200 bg-amber-50 px-2 py-0.5 text-amber-700">Berubah: {{ syncSummary.changed ?? 0 }}</span>
                    <span class="inline-flex items-center rounded-md border border-slate-200 bg-slate-50 px-2 py-0.5 text-slate-500">Sama: {{ syncSummary.unchanged ?? 0 }}</span>
                    <span class="inline-flex items-center rounded-md border border-slate-200 bg-slate-50 px-2 py-0.5 text-slate-500">Hilang di Odoo: {{ syncSummary.missing_in_odoo ?? 0 }}</span>
                    <span class="inline-flex items-center rounded-md border border-slate-900 bg-slate-900 px-2 py-0.5 text-white">Dipilih: {{ syncSelected.length }} / {{ syncChanges.length }}</span>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Input v-model="syncSearch" type="search" placeholder="Cari kode / nama..." class="max-w-xs" @update:model-value="syncPage = 1" />
                    <Button variant="outline" size="sm" @click="selectAllSync">Pilih semua</Button>
                    <Button variant="outline" size="sm" @click="clearSync">Hapus pilihan</Button>
                </div>
                <DataTable
                    :columns="syncColumns"
                    :rows="pagedSyncChanges"
                    :selected="syncSelected"
                    row-key="code"
                    selectable
                    :page="syncPage"
                    :total-pages="syncTotalPages"
                    :total="filteredSyncChanges.length"
                    :per-page="syncPerPage"
                    empty-title="Tidak ada perbedaan"
                    empty-message="Data product sudah sinkron dengan Odoo."
                    @update:page="syncPage = $event"
                    @update:per-page="syncPerPage = Number($event); syncPage = 1"
                    @update:selected="syncSelected = $event"
                >
                    <template #cell-status="{ row }">
                        <span class="inline-flex items-center rounded-md border px-2 py-0.5 text-xs" :class="row.status === 'new' ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700'">{{ row.status === 'new' ? 'Baru' : 'Berubah' }}</span>
                        <span v-if="(row.changed_fields ?? []).length" class="mt-1 block max-w-40 whitespace-normal text-[11px] text-slate-500">{{ (row.changed_fields ?? []).join(', ') }}</span>
                    </template>
                    <template #cell-code="{ row }"><b>{{ row.code }}</b></template>
                    <template #cell-name="{ row }">
                        <div v-if="row.status === 'new'" class="whitespace-normal break-words font-medium text-emerald-700">{{ shortText(row.new?.name) }}</div>
                        <div v-else class="whitespace-normal break-words">
                            <span v-if="isFieldChanged(row, 'name')" class="block"><span class="text-slate-400 line-through">{{ shortText(row.old?.name) }}</span><span class="mx-1 text-slate-400">→</span><b>{{ shortText(row.new?.name) }}</b></span>
                            <span v-else class="text-slate-500">{{ shortText(row.new?.name) }}</span>
                        </div>
                    </template>
                    <template #cell-akl="{ row }">
                        <div v-if="row.status === 'new'" class="font-medium text-emerald-700">{{ shortText(row.new?.akl, 30) }}</div>
                        <div v-else>
                            <span v-if="isFieldChanged(row, 'akl')" class="block"><span class="text-slate-400 line-through">{{ shortText(row.old?.akl, 30) }}</span><span class="mx-1 text-slate-400">→</span><b>{{ shortText(row.new?.akl, 30) }}</b></span>
                            <span v-else class="text-slate-500">{{ shortText(row.new?.akl, 30) }}</span>
                        </div>
                    </template>
                    <template #cell-akl_exp="{ row }">
                        <div v-if="row.status === 'new'" class="font-medium text-emerald-700">{{ row.new?.akl_exp ?? '-' }}</div>
                        <div v-else>
                            <span v-if="isFieldChanged(row, 'akl_exp')" class="block"><span class="text-slate-400 line-through">{{ row.old?.akl_exp ?? '-' }}</span><span class="mx-1 text-slate-400">→</span><b>{{ row.new?.akl_exp ?? '-' }}</b></span>
                            <span v-else class="text-slate-500">{{ row.new?.akl_exp ?? '-' }}</span>
                        </div>
                    </template>
                    <template #cell-desc="{ row }">
                        <div v-if="row.status === 'new'" class="whitespace-normal break-words text-emerald-700" :title="row.new?.desc ?? ''">{{ shortText(row.new?.desc) }}</div>
                        <div v-else class="whitespace-normal break-words" :title="isFieldChanged(row, 'desc') ? `DB: ${row.old?.desc ?? '-'}\nOdoo: ${row.new?.desc ?? '-'}` : (row.new?.desc ?? '')">
                            <span v-if="isFieldChanged(row, 'desc')" class="block"><span class="text-slate-400 line-through">{{ shortText(row.old?.desc) }}</span><span class="mx-1 text-slate-400">→</span><b>{{ shortText(row.new?.desc) }}</b></span>
                            <span v-else class="text-slate-500">{{ shortText(row.new?.desc) }}</span>
                        </div>
                    </template>
                </DataTable>
                <div v-if="syncMissing.length" class="rounded-lg border border-dashed p-3">
                    <p class="mb-2 text-xs text-slate-500">Ada di DB tapi tidak ada di Odoo (info saja, tidak diubah): {{ syncMissing.length }}</p>
                    <ul class="max-h-28 space-y-1 overflow-y-auto text-xs">
                        <li v-for="m in syncMissing.slice(0, 20)" :key="m.code" class="font-mono">{{ m.code }} — {{ m.name ?? '-' }}</li>
                    </ul>
                    <p v-if="syncMissing.length > 20" class="mt-1 text-xs text-slate-400">+ {{ syncMissing.length - 20 }} lainnya</p>
                </div>
            </div>
            <template #footer>
                <Button variant="ghost" @click="syncPreviewOpen = false">Batal</Button>
                <Button :disabled="syncSelected.length === 0 || syncApplying" @click="applySync"><Save /> Terapkan ({{ syncSelected.length }})</Button>
            </template>
        </AppModal>

        <AppModal v-model:open="aklOpen" :title="aklTitle" size="2xl" persistent>
            <div class="space-y-3">
                <div class="flex flex-wrap gap-2 text-xs">
                    <span class="inline-flex items-center rounded-md border border-amber-200 bg-amber-50 px-2 py-0.5 text-amber-700">Beda: {{ aklSummary.different }}</span>
                    <span class="inline-flex items-center rounded-md border border-slate-200 bg-slate-50 px-2 py-0.5 text-slate-500">Sama: {{ aklSummary.same }}</span>
                    <span class="inline-flex items-center rounded-md border border-slate-200 bg-slate-50 px-2 py-0.5 text-slate-500">Tidak ada di DB: {{ aklSummary.not_found }}</span>
                    <span class="inline-flex items-center rounded-md border border-slate-900 bg-slate-900 px-2 py-0.5 text-white">Dipilih: {{ aklSelected.length }} / {{ aklMatched.length }}</span>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button variant="outline" size="sm" @click="aklDownloadTemplate"><Download /> Template</Button>
                    <Button variant="outline" size="sm" @click="aklFileInput?.click()"><Upload /> {{ aklFileName || 'Pilih file' }}</Button>
                    <input ref="aklFileInput" type="file" accept=".xlsx,.csv,.txt" class="hidden" @change="(e) => { aklPickFile(e.target.files?.[0]); e.target.value = ''; }" />
                    <Button variant="outline" size="sm" :disabled="!aklFileRows.length" @click="aklClear"><Trash2 /> Bersihkan tabel</Button>
                    <span class="text-xs text-muted-foreground">Kolom: code | desc | akl | akl_exp • .xlsx/.csv maks 10MB • desc diabaikan</span>
                </div>
                <div
                    role="button"
                    tabindex="0"
                    class="flex min-h-20 cursor-pointer flex-col items-center justify-center gap-1 rounded-lg border-2 border-dashed p-4 text-center"
                    :class="aklDragging ? 'border-primary bg-primary/5' : 'border-input hover:border-primary'"
                    @click="aklFileInput?.click()"
                    @keydown.enter="aklFileInput?.click()"
                    @dragover.prevent="aklDragging = true"
                    @dragleave="aklDragging = false"
                    @drop.prevent="(e) => { aklDragging = false; aklPickFile(e.dataTransfer?.files?.[0]); }"
                >
                    <Upload class="size-5 text-muted-foreground" />
                    <p class="text-xs">Tarik file ke sini atau klik untuk pilih</p>
                </div>
                <p v-if="aklSkipped.length" class="text-xs text-amber-600">{{ aklSkipped.length }} baris dilewati: {{ aklSkipped.slice(0, 3).join(' ') }}</p>
                <div class="flex flex-wrap items-center gap-2">
                    <Input v-model="aklSearch" type="search" placeholder="Cari kode / AKL..." class="max-w-xs" @update:model-value="aklPage = 1" />
                    <Button variant="outline" size="sm" @click="aklSelectDifferent">Pilih yang beda</Button>
                    <Button variant="outline" size="sm" @click="aklSelected = []">Hapus pilihan</Button>
                    <Button variant="outline" size="sm" :disabled="!aklFileRows.length || aklChecking" @click="aklCheckIzinEdar"><BadgeCheck /> Cek Exp Izin Edar</Button>
                </div>
                <DataTable
                    :columns="aklColumns"
                    :rows="pagedAkl"
                    :selected="aklSelected"
                    row-key="code"
                    selectable
                    :page="aklPage"
                    :total-pages="aklTotalPages"
                    :total="filteredAkl.length"
                    :per-page="aklPerPage"
                    empty-title="Belum ada file"
                    empty-message="Pilih file .xlsx/.csv dengan kolom code, desc, akl, akl_exp."
                    @update:page="aklPage = $event"
                    @update:per-page="aklPerPage = Number($event); aklPage = 1"
                    @update:selected="aklSelected = $event"
                >
                    <template #cell-status="{ row }">
                        <span class="inline-flex items-center rounded-md border px-2 py-0.5 text-xs" :class="row.status === 'different' ? 'border-amber-200 bg-amber-50 text-amber-700' : row.status === 'same' ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-slate-200 bg-slate-50 text-slate-500'">{{ row.status === 'different' ? 'Beda' : row.status === 'same' ? 'Sama' : 'Tidak ada' }}</span>
                        <span v-if="(row.changed_fields ?? []).length" class="mt-1 block text-[11px] text-slate-500">{{ (row.changed_fields ?? []).join(', ') }}</span>
                    </template>
                    <template #cell-code="{ row }"><b>{{ row.code }}</b></template>
                    <template #cell-akl="{ row }">
                        <span v-if="row.status === 'not_found'" class="text-slate-500">{{ row.akl ?? '-' }}</span>
                        <span v-else-if="(row.changed_fields ?? []).includes('akl')" class="block"><span class="text-slate-400 line-through">{{ row.db?.akl ?? '-' }}</span><span class="mx-1 text-slate-400">→</span><b>{{ row.akl ?? '-' }}</b></span>
                        <span v-else class="text-slate-500">{{ row.akl ?? '-' }}</span>
                    </template>
                    <template #cell-akl_exp="{ row }">
                        <span v-if="row.status === 'not_found'" class="text-slate-500">{{ row.akl_exp ?? '-' }}</span>
                        <span v-else-if="(row.changed_fields ?? []).includes('akl_exp')" class="block"><span class="text-slate-400 line-through">{{ row.db?.akl_exp ?? '-' }}</span><span class="mx-1 text-slate-400">→</span><b>{{ row.akl_exp ?? '-' }}</b></span>
                        <span v-else class="text-slate-500">{{ row.akl_exp ?? '-' }}</span>
                        <span v-if="row.izin_exp" class="mt-1 block text-[11px]" :class="row.izin_state === 'older' ? 'text-slate-400' : 'text-emerald-600'">Izin: {{ row.izin_exp }}{{ row.izin_state === 'newer' ? ' (dipakai)' : row.izin_state === 'same' ? ' (sama)' : ' (lebih lama)' }}</span>
                    </template>
                    <template #cell-desc="{ row }"><span class="text-slate-500" :title="row.desc ?? ''">{{ shortText(row.desc, 60) }}</span></template>
                    <template #actions="{ row }">
                        <Button variant="ghost" size="sm" title="Hapus baris ini" @click="aklRemoveRow(row)"><Trash2 /></Button>
                    </template>
                </DataTable>
                <p class="text-xs text-muted-foreground">Cocok by code vs data tabel ini ({{ aklDbMap.size }} product dimuat). Yang disimpan hanya AKL + AKL Exp untuk kode yang ada di DB. Tombol Cek Exp Izin Edar mengisi exp terbaru dari tabel izin edar (nomor = AKL) — hanya bila lebih baru, yang lebih lama dibiarkan.</p>
            </div>
            <template #footer>
                <Button variant="ghost" @click="aklOpen = false">Batal</Button>
                <Button :disabled="aklSelected.length === 0 || aklApplying" @click="aklApplySelected"><Save /> Terapkan ({{ aklSelected.length }})</Button>
            </template>
        </AppModal>
    </AppLayout>
</template>
