<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { CheckCircle2, Copy, Download, Eye, FileSpreadsheet, RefreshCw, Save, Share, Trash2, Upload, X, XCircle } from '@lucide/vue';
import AppLayout from '@/components/AppLayout.vue';
import PageHeader from '@/components/PageHeader.vue';
import DataTable from '@/components/DataTable.vue';
import AppModal from '@/components/AppModal.vue';
import CopyButton from '@/components/CopyButton.vue';
import TableToolbar from '@/components/TableToolbar.vue';
import FormField from '@/components/FormField.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import Button from '@/components/ui/Button.vue';
import Card from '@/components/ui/Card.vue';
import { useTableQuery } from '@/composables/useTableQuery';
import { useBlock } from '@/composables/useBlock';
import { useConfirm } from '@/composables/useConfirm';
import { useToast } from '@/composables/useToast';
import api from '@/lib/axios';
import web from '@/lib/web';
import { copyRows, copyText } from '@/lib/export';
import { formatDateDMY } from '@/lib/format';
import { getSheetMatrix, loadExcelWorkbook, workbookSheetNames } from '@/lib/excel';

const props = defineProps({
    title: { type: String, default: 'Data Izin Edar' },
    filters: { type: Object, default: () => ({}) },
    kategoriList: { type: Array, default: () => ['AKD', 'AKL', 'PKD', 'PKL', 'Lainnya'] },
});

const toast = useToast();
const { confirm } = useConfirm();
const { withBlock } = useBlock();
const query = useTableQuery(
    (p) => api.get('/izin-edars', {
        params: {
            ...p,
            kategori: kategoriBox.value || undefined,
            pendaftar: pendaftarBox.value || undefined,
            pabrik: pabrikBox.value || undefined,
        },
    }),
    { search: props.filters.search ?? '', page: Number(props.filters.page ?? 1) },
);

const searchBox = ref(props.filters.search ?? '');
const kategoriBox = ref(props.filters.kategori ?? '');
const pendaftarBox = ref(props.filters.pendaftar ?? '');
const pabrikBox = ref(props.filters.pabrik ?? '');
function onKategori(v) {
    kategoriBox.value = v;
    query.fetch();
    searchPendaftar(pendaftarSearchKey.value);
    searchPabrik(pabrikSearchKey.value);
}
function onPendaftar(v) {
    pendaftarBox.value = v;
    query.fetch();
}
function onPabrik(v) {
    pabrikBox.value = v;
    query.fetch();
}
function resetFilter() {
    searchBox.value = '';
    kategoriBox.value = '';
    pendaftarBox.value = '';
    pabrikBox.value = '';
    query.setSearch('', 0);
    searchPendaftar('');
    searchPabrik('');
}
const activeCount = computed(
    () =>
        (kategoriBox.value ? 1 : 0)
        + (pendaftarBox.value ? 1 : 0)
        + (pabrikBox.value ? 1 : 0),
);

// ── Options async unique dari DB (distinct + limit 50) ──
const pendaftarOptions = ref([]);
const pabrikOptions = ref([]);
const loadingPendaftar = ref(false);
const loadingPabrik = ref(false);
const pendaftarSearchKey = ref('');
const pabrikSearchKey = ref('');
const knownPendaftar = ref(new Map());
const knownPabrik = ref(new Map());

function withCurrentPendaftar(list) {
    const cur = pendaftarBox.value ? knownPendaftar.value.get(String(pendaftarBox.value)) : null;
    if (cur && !list.some((o) => String(o.value) === String(cur.value))) {
        return [cur, ...list];
    }
    return list;
}

function withCurrentPabrik(list) {
    const cur = pabrikBox.value ? knownPabrik.value.get(String(pabrikBox.value)) : null;
    if (cur && !list.some((o) => String(o.value) === String(cur.value))) {
        return [cur, ...list];
    }
    return list;
}

async function searchPendaftar(keyword) {
    const q = (keyword ?? '').trim();
    pendaftarSearchKey.value = q;
    if (pendaftarBox.value) {
        knownPendaftar.value.set(String(pendaftarBox.value), { value: pendaftarBox.value, label: pendaftarBox.value });
    }
    loadingPendaftar.value = true;
    try {
        const res = await api.get('/izin-edars/options', {
            params: { field: 'pendaftar', q, kategori: kategoriBox.value || undefined },
            silent: true,
        });
        const body = res.data?.data ?? [];
        const found = body.map((o) => ({ value: o.value ?? o, label: o.label ?? o }));
        found.forEach((o) => knownPendaftar.value.set(String(o.value), o));
        pendaftarOptions.value = withCurrentPendaftar(found);
    } catch {
        pendaftarOptions.value = withCurrentPendaftar([]);
    } finally {
        loadingPendaftar.value = false;
    }
}

async function searchPabrik(keyword) {
    const q = (keyword ?? '').trim();
    pabrikSearchKey.value = q;
    if (pabrikBox.value) {
        knownPabrik.value.set(String(pabrikBox.value), { value: pabrikBox.value, label: pabrikBox.value });
    }
    loadingPabrik.value = true;
    try {
        const res = await api.get('/izin-edars/options', {
            params: { field: 'pabrik', q, kategori: kategoriBox.value || undefined },
            silent: true,
        });
        const body = res.data?.data ?? [];
        const found = body.map((o) => ({ value: o.value ?? o, label: o.label ?? o }));
        found.forEach((o) => knownPabrik.value.set(String(o.value), o));
        pabrikOptions.value = withCurrentPabrik(found);
    } catch {
        pabrikOptions.value = withCurrentPabrik([]);
    } finally {
        loadingPabrik.value = false;
    }
}

const columns = [
    { key: 'kategori', label: 'Kategori', align: 'center' },
    { key: 'nomor_izin_edar', label: 'No Izin', mono: true },
    { key: 'tgl_terbit', label: 'Tgl Terbit', mono: true },
    { key: 'tgl_exp', label: 'Tgl Exp', mono: true },
    { key: 'merk', label: 'Merk', wrap: true, maxWidth: '180px' },
    { key: 'jenis_produk', label: 'Jenis Produk', wrap: true, maxWidth: '200px' },
    { key: 'pendaftar', label: 'Pendaftar', wrap: true, maxWidth: '180px' },
    { key: 'pabrik', label: 'Pabrik', wrap: true, maxWidth: '180px' },
];
const perPageOptions = [10, 25, 50, 100, 200];
const kategoriOptions = computed(() => props.kategoriList.map((k) => ({ value: k, label: k })));

const KAT_COLORS = {
    AKD: 'bg-sky-50 text-sky-700 border-sky-200',
    AKL: 'bg-violet-50 text-violet-700 border-violet-200',
    PKD: 'bg-amber-50 text-amber-700 border-amber-200',
    PKL: 'bg-green-50 text-green-700 border-green-200',
};
function katClass(kat) {
    return KAT_COLORS[kat] ?? 'bg-slate-100 text-slate-600 border-slate-200';
}

function expClass(tglExp) {
    if (!tglExp) {
        return '';
    }
    const exp = new Date(tglExp);
    if (Number.isNaN(exp.getTime())) {
        return '';
    }
    const diff = Math.ceil((exp - new Date()) / 86400000);
    if (diff < 0) {
        return 'font-semibold text-red-600';
    }
    if (diff <= 30) {
        return 'font-semibold text-amber-600';
    }
    return '';
}

const exportRows = computed(() =>
    query.rows.value.map((r) => ({
        kategori: r.kategori ?? '',
        nomor: r.nomor_izin_edar ?? '',
        terbit: formatDateDMY(r.tgl_terbit),
        exp: formatDateDMY(r.tgl_exp),
        merk: r.merk ?? '',
        jenis: r.jenis_produk ?? '',
        pendaftar: r.pendaftar ?? '',
        pabrik: r.pabrik ?? '',
    })),
);

// Detail modal
const detailOpen = ref(false);
const detail = ref(null);
const detailLoading = ref(false);
async function openDetail(row) {
    detailOpen.value = true;
    detailLoading.value = true;
    await withBlock(async () => {
        try {
            const res = await api.get(`/izin-edars/${row.id}`, { block: true, silent: true });
            detail.value = res.data?.data ?? res.data;
        } catch (e) {
            detail.value = row;
            toast.error(e.response?.data?.message ?? 'Gagal memuat detail.');
        } finally {
            detailLoading.value = false;
        }
    });
}
function detailPairs() {
    const d = detail.value ?? {};
    const val = (v) => (v === null || v === undefined || String(v).trim() === '' ? '-' : String(v));
    const pairs = [
        { label: 'Kategori', value: val(d.kategori), copy: val(d.kategori) },
        { label: 'No. Izin Edar', value: val(d.nomor_izin_edar), copy: val(d.nomor_izin_edar) },
        { label: 'Tgl Terbit', value: formatDateDMY(d.tgl_terbit), copy: formatDateDMY(d.tgl_terbit) },
        { label: 'Tgl Expired', value: formatDateDMY(d.tgl_exp), copy: formatDateDMY(d.tgl_exp) },
        { label: 'Merk', value: val(d.merk), copy: val(d.merk) },
        { label: 'Jenis Produk', value: val(d.jenis_produk), copy: val(d.jenis_produk) },
        { label: 'Pendaftar', value: val(d.pendaftar), copy: val(d.pendaftar) },
        { label: 'Alamat Pendaftar', value: val(d.alamat_pendaftar), copy: val(d.alamat_pendaftar) },
        { label: 'Pabrik', value: val(d.pabrik), copy: val(d.pabrik) },
        { label: 'Alamat Pabrik', value: val(d.alamat_pabrik), copy: val(d.alamat_pabrik) },
    ];
    if (d.sub_kategori) {
        pairs.push({ label: 'Sub Kategori', value: val(d.sub_kategori), copy: val(d.sub_kategori) });
    }
    if (d.kelompok_produk) {
        pairs.push({ label: 'Kelompok Produk', value: val(d.kelompok_produk), copy: val(d.kelompok_produk) });
    }
    if (d.tipe) {
        pairs.push({ label: 'Tipe', value: val(d.tipe), copy: val(d.tipe) });
    }
    if (d.kelas) {
        pairs.push({ label: 'Kelas', value: val(d.kelas), copy: val(d.kelas) });
    }
    if (d.kelas_resiko) {
        pairs.push({ label: 'Kelas Resiko', value: val(d.kelas_resiko), copy: val(d.kelas_resiko) });
    }
    if (d.pabrik2) {
        pairs.push({ label: 'Pabrik 2', value: val(d.pabrik2), copy: val(d.pabrik2) });
    }
    return pairs;
}

// Copy text full (samakan Blade: semua field "Key: value" per baris)
// Kolom list ramping → ambil detail penuh dulu bila field alamat belum ada.
async function copyRowFull(row) {
    const r = row ?? {};
    let full = r;
    if (r.id && (r.alamat_pendaftar === undefined || r.alamat_pabrik === undefined)) {
        try {
            const res = await api.get(`/izin-edars/${r.id}`, { silent: true });
            full = res.data?.data ?? res.data ?? r;
        } catch {
            full = r;
        }
    }
    const f = full ?? {};
    const fields = [
        ['Kategori', f.kategori ?? '-'], ['No. Izin Edar', f.nomor_izin_edar ?? '-'],
        ['Tgl Terbit', formatDateDMY(f.tgl_terbit)], ['Tgl Expired', formatDateDMY(f.tgl_exp)],
        ['Merk', f.merk ?? '-'], ['Jenis Produk', f.jenis_produk ?? '-'],
        ['Pendaftar', f.pendaftar ?? '-'], ['Alamat Pendaftar', f.alamat_pendaftar ?? '-'],
        ['Pabrik', f.pabrik ?? '-'], ['Alamat Pabrik', f.alamat_pabrik ?? '-'],
    ];
    if (f.sub_kategori) {
        fields.push(['Sub Kategori', f.sub_kategori]);
    }
    if (f.kelompok_produk) {
        fields.push(['Kelompok Produk', f.kelompok_produk]);
    }
    if (f.tipe) {
        fields.push(['Tipe', f.tipe]);
    }
    if (f.kelas) {
        fields.push(['Kelas', f.kelas]);
    }
    if (f.kelas_resiko) {
        fields.push(['Kelas Resiko', f.kelas_resiko]);
    }
    if (f.pabrik2) {
        fields.push(['Pabrik 2', f.pabrik2]);
    }
    copyText(fields.map(([k, v]) => `${k}: ${v}`).join('\n'), 'Data disalin ke clipboard.');
}

// Copy ke AKL (info + pesan inline + auto-tutup sukses)
const copyOpen = ref(false);
const copyRow = ref(null);
const copyMsg = ref('');
const copyOk = ref(false);
const copying = ref(false);
function openCopy(row) {
    copyRow.value = row;
    copyMsg.value = '';
    copyOk.value = false;
    copyOpen.value = true;
}
async function doCopy() {
    copyMsg.value = '';
    copying.value = true;
    try {
        const res = await web.post('/akls/copy-from-izin', { izin_edar_id: copyRow.value.id }, { silent: true, block: true });
        copyMsg.value = res.data?.message ?? 'Berhasil dicopy ke AKL.';
        copyOk.value = true;
        toast.success(copyMsg.value);
        setTimeout(() => {
            copyOpen.value = false;
        }, 1200);
    } catch (e) {
        copyMsg.value = e.response?.data?.message ?? 'Gagal copy ke AKL.';
        copyOk.value = false;
    } finally {
        copying.value = false;
    }
}

// ── Sync (download via queue, samakan _sync.blade.php) ──
const STATUS_LABELS = {
    pending: 'Menunggu', downloading: 'Mengunduh', downloaded: 'Unduhan Selesai',
    failed: 'Gagal', idle: 'Tidak Aktif', stopped: 'Dihentikan', completed: 'Selesai', importing: 'Mengimpor',
};
const STATUS_COLORS = {
    pending: 'bg-slate-100 text-slate-600 border-slate-200',
    downloading: 'bg-sky-50 text-sky-700 border-sky-200',
    downloaded: 'bg-green-50 text-green-700 border-green-200',
    failed: 'bg-red-50 text-red-700 border-red-200',
    idle: 'bg-slate-100 text-slate-600 border-slate-200',
    stopped: 'bg-amber-50 text-amber-700 border-amber-200',
    completed: 'bg-green-50 text-green-700 border-green-200',
    importing: 'bg-violet-50 text-violet-700 border-violet-200',
};
function statusLabel(s) {
    return STATUS_LABELS[s] ?? s;
}
function statusClass(s) {
    return STATUS_COLORS[s] ?? STATUS_COLORS.idle;
}

const syncLog = ref(null);
const syncVisible = ref(false);
const syncStarting = ref(false);
const POLL_INTERVAL_MS = 15000;
let pollTimer = null;
let hideTimer = null;

const syncCats = computed(() => {
    const cats = syncLog.value?.categories ?? {};
    if (Array.isArray(cats)) {
        return cats.map((c) => ({ name: c.kategori ?? c.name, ...c }));
    }
    return Object.entries(cats).map(([name, c]) => ({ name, ...(c ?? {}) }));
});
const syncPct = computed(() => {
    // Persen blended dari backend (rata-rata per kategori: byte saat
    // download, baris saat import). Selalu ada begitu sync dimulai.
    const backendPct = syncLog.value?.progress_percent;
    if (typeof backendPct === 'number') {
        return Math.round(backendPct);
    }
    const cats = syncCats.value;
    if (cats.length === 0) {
        return 0;
    }
    const done = cats.filter((c) => ['downloaded', 'imported', 'failed'].includes(c.status)).length;
    return Math.round((done / cats.length) * 100);
});
const syncText = computed(() => {
    const cats = syncCats.value;
    const label = statusLabel(syncLog.value?.status ?? 'idle');
    if (cats.length === 0) {
        return label;
    }
    const done = cats.filter((c) => ['downloaded', 'imported', 'failed'].includes(c.status)).length;
    return `${label} — ${done} / ${cats.length} file`;
});
const showReset = computed(() => {
    const st = syncLog.value?.status ?? 'idle';
    return syncLog.value?.is_running || syncLog.value?.can_stop
        || (syncLog.value?.is_stale && ['pending', 'downloading', 'importing'].includes(st))
        || st === 'failed' || st === 'stopped';
});

async function loadProgress(silent = true) {
    try {
        const res = await api.get('/izin-edars/sync/progress', { silent });
        syncLog.value = res.data;
        const st = res.data?.status;
        if (['completed', 'failed', 'idle', 'stopped'].includes(st)) {
            stopPolling();
        }
        if (st === 'completed') {
            clearTimeout(hideTimer);
            hideTimer = setTimeout(() => {
                syncVisible.value = false;
            }, 5000);
        }
    } catch {
        // abaikan
    }
}
function startPolling() {
    stopPolling();
    loadProgress(true);
    pollTimer = setInterval(() => loadProgress(true), POLL_INTERVAL_MS);
}
function stopPolling() {
    if (pollTimer) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
}
// Hemat request: hentikan polling saat tab hidden, lanjutkan saat visible.
function handleVisibilityChange() {
    if (document.hidden) {
        stopPolling();
        return;
    }
    if (!syncVisible.value) {
        return;
    }
    loadProgress(true).then(() => {
        if (syncLog.value?.is_running && !pollTimer) {
            stopPolling();
            pollTimer = setInterval(() => loadProgress(true), POLL_INTERVAL_MS);
        }
    });
}
function syncBusyToast() {
    toast.warning('Download sedang berjalan. Gunakan Cancel / Reset di kartu Sync untuk memaksa berhenti.');
    syncVisible.value = true;
    startPolling();
}
async function triggerSync(url = '/izin-edars/sync') {
    await loadProgress(true);
    if (syncLog.value?.is_running) {
        syncBusyToast();
        return;
    }
    syncStarting.value = true;
    try {
        const res = await api.post(url, {}, { silent: true });
        if (res.data?.success === false) {
            if (res.data?.can_stop) {
                syncBusyToast();
            } else {
                toast.error(res.data?.message ?? 'Gagal memulai sync.');
            }
            return;
        }
        syncVisible.value = true;
        startPolling();
    } catch (e) {
        if (e.response?.status === 409 && e.response?.data?.can_stop) {
            syncBusyToast();
        } else {
            toast.error(e.response?.data?.message ?? 'Gagal menghubungi server.');
        }
    } finally {
        syncStarting.value = false;
    }
}
async function stopSync() {
    const ok = await confirm({ title: 'Batalkan download?', message: 'Proses download yang berjalan dibatalkan.', confirmText: 'Ya, batalkan', tone: 'destructive' });
    if (!ok) {
        return;
    }
    try {
        await api.post('/izin-edars/sync/stop', {}, { silent: true, block: true });
        stopPolling();
        toast.success('Download dihentikan.');
        query.fetch();
        loadProgress(true);
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal menghentikan sync.');
    }
}
async function resetSync() {
    const ok = await confirm({ title: 'Reset sync log?', message: 'Proses macet dibersihkan agar sync baru bisa mulai.', confirmText: 'Ya, reset', tone: 'destructive' });
    if (!ok) {
        return;
    }
    try {
        await api.delete('/izin-edars/sync/reset', { silent: true, block: true });
        stopPolling();
        syncVisible.value = false;
        toast.success('Sync log direset.');
        query.fetch();
        loadProgress(true);
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal mereset sync log.');
    }
}

// ── File Excel server ──
const files = ref([]);
const filesVisible = ref(false);
function fileSize(bytes) {
    if (!bytes) {
        return '-';
    }
    const units = ['B', 'KB', 'MB', 'GB'];
    const i = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
    return `${(bytes / Math.pow(1024, i)).toFixed(1)} ${units[i]}`;
}

function fmtNum(v) {
    const n = Number(v ?? 0);
    return Number.isFinite(n) ? n.toLocaleString('id-ID') : '0';
}
async function checkFiles() {
    try {
        const res = await api.get('/izin-edars/sync/files', { silent: true, block: true });
        const raw = res.data?.files ?? [];
        files.value = Array.isArray(raw)
            ? raw
            : Object.entries(raw).map(([kategori, info]) => ({ kategori, ...(info ?? {}) }));
        filesVisible.value = true;
        if (!res.data?.has_any) {
            toast.warning(res.data?.message ?? 'Tidak ada file tersimpan.');
        }
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal cek file.');
    }
}
function downloadFile(kat) {
    window.open(`/api/izin-edars/files/${kat}/download`, '_blank');
}
async function deleteFile(kat) {
    const ok = await confirm({ title: `Hapus file ${kat}.xlsx?`, message: 'File di storage server dihapus.', confirmText: 'Ya, hapus', tone: 'destructive' });
    if (!ok) {
        return;
    }
    try {
        const res = await api.delete(`/izin-edars/files/${kat}`, { silent: true, block: true });
        toast.success(res.data?.message ?? 'File dihapus.');
        checkFiles();
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal hapus file.');
    }
}

// ── Import-only: import file tersimpan ke DB tanpa download ulang ──
async function importStoredFiles(kat = null) {
    const label = kat ?? 'semua file tersimpan';
    const ok = await confirm({ title: `Import ${label} ke DB?`, message: 'Data diimport dari file Excel di server (tanpa download ulang).', confirmText: 'Ya, import' });
    if (!ok) {
        return;
    }
    try {
        const res = await api.post('/izin-edars/sync/import', kat ? { kategori: kat } : {}, { silent: true, block: true });
        toast.success(res.data?.message ?? 'Import dimulai.');
        syncVisible.value = true;
        startPolling();
    } catch (e) {
        if (e.response?.status === 409) {
            syncBusyToast();
        } else {
            toast.error(e.response?.data?.message ?? 'Gagal memulai import.');
        }
    }
}

// ── Hapus data per kategori ──
async function deleteKategori(kat) {
    const ok = await confirm({ title: `Hapus data ${kat}?`, message: 'Seluruh baris kategori ini dihapus permanen.', confirmText: 'Ya, hapus', tone: 'destructive' });
    if (!ok) {
        return;
    }
    try {
        const res = await api.delete(`/izin-edars/kategori/${kat}`, { silent: true, block: true });
        toast.success(res.data?.message ?? `Data ${kat} dihapus.`);
        query.fetch();
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal hapus data.');
    }
}
async function deleteAll() {
    const ok = await confirm({ title: 'Hapus SEMUA data?', message: 'PKD + PKL + AKD + AKL dihapus permanen.', confirmText: 'Ya, hapus semua', tone: 'destructive' });
    if (!ok) {
        return;
    }
    let failed = 0;
    for (const kat of ['PKD', 'PKL', 'AKD', 'AKL']) {
        try {
            await api.delete(`/izin-edars/kategori/${kat}`, { silent: true, block: true });
        } catch {
            failed++;
        }
    }
    if (failed > 0) {
        toast.warning('Sebagian data gagal dihapus.');
    } else {
        toast.success('Semua data dihapus.');
    }
    query.fetch();
}

// ── Upload Excel (SheetJS xlsx, batch 500, samakan _upload.blade.php) ──
const HEADER_TRANSLATION = {
    NOMOR: 'nomor_izin_edar', 'TGL TERBIT': 'tgl_terbit', 'TGL EXP': 'tgl_exp', MERK: 'merk',
    'JENIS PRODUK': 'jenis_produk', PENDAFTAR: 'pendaftar', 'ALAMAT PENDAFTAR': 'alamat_pendaftar',
    PABRIK: 'pabrik', 'ALAMAT PABRIK': 'alamat_pabrik', 'SUB KATEGORI': 'sub_kategori',
    'KELOMPOK PRODUK': 'kelompok_produk', TIPE: 'tipe', KELAS: 'kelas', 'KELAS RESIKO': 'kelas_resiko', PABRIK2: 'pabrik2',
};
const uploadOpen = ref(false);
const uploadKategori = ref('');
const uploadFile = ref(null);
const uploadName = ref('');
const uploadSize = ref('');
const uploadPct = ref(0);
const uploadText = ref('');
const uploading = ref(false);
// Ringkasan + retry: simpan baris ter-parse agar batch gagal bisa dikirim ulang.
const uploadDataRows = ref([]);
const uploadFailed = ref([]);
const uploadImported = ref(0);
const uploadTotalRows = ref(0);
const uploadDone = ref(false);
const retrying = ref(false);
let importCancelled = false;
function sleep(ms) {
    return new Promise((r) => setTimeout(r, ms));
}
function batchErrorInfo(e) {
    const status = e?.response?.status ?? null;
    let message = e?.response?.data?.message ?? e?.message ?? 'Gagal mengirim batch.';
    if (status === 429) {
        message = `Rate limited (429) — ${e?.response?.data?.message ?? 'terlalu banyak request. Coba retry dengan jeda.'}`;
    }
    return { status, message };
}
function openUpload() {
    uploadKategori.value = '';
    uploadFile.value = null;
    uploadName.value = '';
    uploadSize.value = '';
    uploadPct.value = 0;
    uploadText.value = '';
    uploading.value = false;
    importCancelled = false;
    uploadDataRows.value = [];
    uploadFailed.value = [];
    uploadImported.value = 0;
    uploadTotalRows.value = 0;
    uploadDone.value = false;
    retrying.value = false;
    uploadOpen.value = true;
}
function onPickFile() {
    const file = uploadFile.value?.files?.[0];
    if (!file) {
        return;
    }
    const ext = file.name.split('.').pop().toLowerCase();
    if (ext !== 'xlsx') {
        toast.error('Simpan sebagai .xlsx dulu, file .xls tidak didukung.');
        uploadFile.value.value = '';
        uploadName.value = '';
        return;
    }
    if (file.size > 200 * 1024 * 1024) {
        toast.error('Ukuran file maksimal 200MB');
        uploadFile.value.value = '';
        uploadName.value = '';
        return;
    }
    uploadName.value = file.name;
    uploadSize.value = fileSize(file.size);
}
function onDrop(e) {
    e.preventDefault();
    if (uploading.value) {
        return;
    }
    const files = e.dataTransfer?.files;
    if (files?.length && uploadFile.value) {
        uploadFile.value.files = files;
        onPickFile();
    }
}
function formatISO(d) {
    if (!(d instanceof Date) || Number.isNaN(d.getTime())) {
        return null;
    }
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}
function cancelUpload() {
    importCancelled = true;
}
async function sendOneBatch(batchNo, slice, attempt = 1) {
    try {
        const res = await api.post('/izin-edars/import-batch', { kategori: uploadKategori.value, rows: slice }, { silent: true, block: true });
        if (res.data?.success) {
            return res.data?.imported ?? slice.length;
        }
        throw new Error(res.data?.message ?? `Batch ${batchNo} ditolak server.`);
    } catch (e) {
        const { status } = batchErrorInfo(e);
        // 429 → hormati Retry-After lalu coba lagi (maks 3x) sebelum dinyatakan gagal.
        if (status === 429 && attempt < 3 && !importCancelled) {
            const retryAfter = Number(e?.response?.headers?.['retry-after'] ?? 0);
            const waitMs = (Number.isFinite(retryAfter) && retryAfter > 0 ? retryAfter * 1000 : 2000 * attempt);
            uploadText.value = `Batch ${batchNo} kena 429 — jeda ${Math.round(waitMs / 1000)} dtk lalu retry (${attempt}/3)...`;
            await sleep(waitMs);
            return sendOneBatch(batchNo, slice, attempt + 1);
        }
        throw e;
    }
}
function failedEntry(batchNo, slice, e) {
    const BATCH = 500;
    const { status, message } = batchErrorInfo(e);
    return {
        batchNo,
        from: (batchNo - 1) * BATCH + 1,
        to: (batchNo - 1) * BATCH + slice.length,
        count: slice.length,
        status,
        message,
    };
}
async function doUpload() {
    if (!uploadKategori.value) {
        toast.warning('Pilih kategori dulu.');
        return;
    }
    const file = uploadFile.value?.files?.[0];
    if (!file) {
        toast.warning('Pilih file Excel dulu.');
        return;
    }
    await loadProgress(true);
    if (syncLog.value?.is_running) {
        uploadOpen.value = false;
        syncBusyToast();
        return;
    }
    importingReset();
    uploading.value = true;
    try {
        uploadText.value = 'Membaca file Excel di browser...';
        const buf = await file.arrayBuffer();
        if (importCancelled) {
            return importingReset();
        }
        uploadPct.value = 5;
        uploadText.value = 'Mem-parse file Excel...';
        const workbook = await loadExcelWorkbook(buf);
        const names = workbookSheetNames(workbook);
        if (names.length === 0) {
            throw new Error('Sheet tidak ditemukan dalam file Excel.');
        }
        uploadPct.value = 10;
        const allRows = await getSheetMatrix(workbook, names[0]);
        if (allRows.length === 0) {
            throw new Error('File Excel kosong.');
        }
        let headerIdx = -1;
        let headerMap = {};
        for (let i = 0; i < Math.min(allRows.length, 100); i++) {
            const norm = (allRows[i] ?? []).map((h) => String(h ?? '').trim().toUpperCase());
            if (norm.includes('NOMOR') || norm.includes('MERK')) {
                headerIdx = i;
                norm.forEach((h, ci) => {
                    if (HEADER_TRANSLATION[h]) {
                        headerMap[ci] = HEADER_TRANSLATION[h];
                    }
                });
                break;
            }
        }
        if (headerIdx === -1) {
            throw new Error('Header tidak ditemukan. Pastikan ada kolom "NOMOR" atau "MERK".');
        }
        const dataRows = [];
        for (let i = headerIdx + 1; i < allRows.length; i++) {
            const row = allRows[i];
            if (!row || !row.some((v) => v !== null && v !== undefined && String(v).trim() !== '')) {
                continue;
            }
            const rec = {};
            Object.entries(headerMap).forEach(([ci, col]) => {
                let v = row[Number(ci)] ?? null;
                if (typeof v === 'string') {
                    v = v.trim() || null;
                }
                if (v instanceof Date) {
                    v = formatISO(v);
                }
                rec[col] = v;
            });
            if (rec.nomor_izin_edar && String(rec.nomor_izin_edar).trim() !== '') {
                dataRows.push(rec);
            }
        }
        if (dataRows.length === 0) {
            throw new Error('Tidak ada data valid setelah header.');
        }
        const BATCH = 500;
        const total = Math.ceil(dataRows.length / BATCH);
        uploadDataRows.value = dataRows;
        uploadTotalRows.value = dataRows.length;
        uploadFailed.value = [];
        uploadImported.value = 0;
        uploadDone.value = false;
        let imported = 0;
        let authStopped = false;
        uploadPct.value = 20;
        uploadText.value = `${dataRows.length} baris ditemukan. Mengirim ke server...`;
        for (let b = 0; b < total; b++) {
            if (importCancelled) {
                break;
            }
            const batchNo = b + 1;
            const slice = dataRows.slice(b * BATCH, (b + 1) * BATCH);
            uploadPct.value = 20 + Math.round((b / total) * 80);
            uploadText.value = `Batch ${batchNo}/${total} — ${imported} / ${dataRows.length} baris`;
            try {
                imported += await sendOneBatch(batchNo, slice);
                uploadImported.value = imported;
            } catch (e) {
                uploadFailed.value.push(failedEntry(batchNo, slice, e));
                // 401 (belum login/sesi berakhir): batch berikutnya pasti ditolak juga —
                // stop total, tandai sisanya gagal tanpa mengirim agar bisa di-retry setelah login.
                // Error lain (422/500/429 habis retry) tetap lanjut ke batch berikutnya.
                if (batchErrorInfo(e).status === 401) {
                    authStopped = true;
                    for (let r = b + 1; r < total; r++) {
                        uploadFailed.value.push(failedEntry(r + 1, dataRows.slice(r * BATCH, (r + 1) * BATCH), e));
                    }
                    break;
                }
            }
            // Jeda antar batch agar tidak menabrak throttle:api (60/menit).
            if (b < total - 1 && !importCancelled) {
                await sleep(600);
            }
        }
        if (importCancelled) {
            toast.warning('Import dibatalkan.');
            return importingReset();
        }
        uploadPct.value = 100;
        uploadDone.value = true;
        const failed = uploadFailed.value.length;
        if (authStopped) {
            uploadText.value = `Dihentikan: belum login / sesi berakhir — ${failed} batch belum terkirim. Login dulu, lalu klik "Retry gagal".`;
            toast.error('Upload dihentikan: belum login. Login dulu, lalu retry batch yang gagal.');
        } else if (failed > 0) {
            uploadText.value = `Selesai dengan ${failed} batch gagal — ${imported} / ${dataRows.length} baris diimport.`;
            toast.warning(`${imported} baris diimport (${failed} batch gagal — bisa retry di bawah).`);
        } else {
            uploadText.value = `Selesai! ${imported} baris diimport.`;
            toast.success(`${imported} baris diimport (${uploadKategori.value}).`);
        }
        query.fetch();
        // Tutup otomatis hanya bila semua sukses; bila ada gagal biarkan modal terbuka untuk retry.
        if (failed === 0) {
            setTimeout(() => {
                uploadOpen.value = false;
            }, 1000);
        }
    } catch (e) {
        toast.error(e.message ?? 'Gagal memproses file.');
        importingReset();
    } finally {
        uploading.value = false;
    }
}
function importingReset() {
    uploadPct.value = 0;
    uploadText.value = '';
}
async function retryFailed() {
    if (retrying.value || uploading.value || uploadFailed.value.length === 0) {
        return;
    }
    const BATCH = 500;
    importCancelled = false;
    retrying.value = true;
    uploading.value = true;
    const pending = [...uploadFailed.value];
    uploadFailed.value = [];
    const total = pending.length;
    let done = 0;
    let authStopped = false;
    for (const item of pending) {
        // Cancel/401: item sisanya tidak dikirim, kembalikan apa adanya ke daftar gagal.
        if (importCancelled || authStopped) {
            uploadFailed.value.push(item);
            continue;
        }
        uploadText.value = `Retry batch ${item.batchNo} (${done + 1}/${total}) — baris ${item.from}–${item.to}...`;
        uploadPct.value = Math.round((done / total) * 100);
        const slice = uploadDataRows.value.slice((item.batchNo - 1) * BATCH, (item.batchNo - 1) * BATCH + item.count);
        try {
            const n = await sendOneBatch(item.batchNo, slice.length ? slice : uploadDataRows.value.slice(item.from - 1, item.to));
            uploadImported.value += n;
            done++;
        } catch (e) {
            uploadFailed.value.push(failedEntry(item.batchNo, slice, e));
            // 401: retry berikutnya pasti ditolak juga — stop, sisanya dipertahankan di daftar gagal.
            if (batchErrorInfo(e).status === 401) {
                authStopped = true;
            }
        }
        if (!importCancelled && !authStopped) {
            await sleep(800);
        }
    }
    uploadPct.value = 100;
    if (uploadFailed.value.length === 0) {
        uploadText.value = `Semua retry berhasil! Total ${uploadImported.value} / ${uploadTotalRows.value} baris diimport.`;
        toast.success('Semua batch gagal berhasil di-retry.');
        query.fetch();
        setTimeout(() => {
            uploadOpen.value = false;
        }, 1200);
    } else if (authStopped) {
        uploadText.value = `Retry dihentikan: belum login / sesi berakhir — ${uploadFailed.value.length} batch belum terkirim. Login dulu, lalu retry lagi.`;
        toast.error('Retry dihentikan: belum login. Login dulu, lalu retry lagi.');
        query.fetch();
    } else {
        uploadText.value = `${uploadFailed.value.length} batch masih gagal — ${uploadImported.value} / ${uploadTotalRows.value} baris diimport.`;
        toast.warning(`${uploadFailed.value.length} batch masih gagal. Bisa retry lagi.`);
        query.fetch();
    }
    retrying.value = false;
    uploading.value = false;
}
async function retrySingle(batchNo) {
    if (retrying.value || uploading.value) {
        return;
    }
    const idx = uploadFailed.value.findIndex((f) => f.batchNo === batchNo);
    if (idx === -1) {
        return;
    }
    const BATCH = 500;
    const item = uploadFailed.value[idx];
    retrying.value = true;
    try {
        const slice = uploadDataRows.value.slice((item.batchNo - 1) * BATCH, (item.batchNo - 1) * BATCH + item.count);
        const n = await sendOneBatch(item.batchNo, slice.length ? slice : uploadDataRows.value.slice(item.from - 1, item.to));
        uploadImported.value += n;
        uploadFailed.value.splice(idx, 1);
        toast.success(`Batch ${item.batchNo} berhasil di-retry (${n} baris).`);
        query.fetch();
        if (uploadFailed.value.length === 0) {
            uploadText.value = `Semua retry berhasil! Total ${uploadImported.value} / ${uploadTotalRows.value} baris diimport.`;
            setTimeout(() => {
                uploadOpen.value = false;
            }, 1200);
        }
    } catch (e) {
        uploadFailed.value[idx] = failedEntry(item.batchNo, uploadDataRows.value.slice((item.batchNo - 1) * BATCH, (item.batchNo - 1) * BATCH + item.count), e);
        toast.error(`Batch ${item.batchNo} masih gagal: ${uploadFailed.value[idx].message}`);
    } finally {
        retrying.value = false;
    }
}

onMounted(() => {
    document.addEventListener('visibilitychange', handleVisibilityChange);
});

onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', handleVisibilityChange);
    stopPolling();
    clearTimeout(hideTimer);
});
query.fetch();
searchPendaftar(pendaftarBox.value);
searchPabrik(pabrikBox.value);
loadProgress(true).then(() => {
    if (syncLog.value?.is_running) {
        syncVisible.value = true;
        startPolling();
    }
});
</script>

<template>
    <AppLayout>
        <PageHeader :title="title">
            <template #actions>
                <Button variant="outline" size="sm" @click="copyRows(exportRows, ['kategori', 'nomor', 'terbit', 'exp', 'merk', 'jenis', 'pendaftar', 'pabrik'], 'izin-edar')"><Copy /> Salin</Button>
                <Button variant="outline" size="sm" @click="checkFiles"><Download /> Cek File</Button>
                <Button variant="outline" size="sm" @click="openUpload"><Upload /> Upload File</Button>
                <Button variant="outline" size="sm" @click="() => { syncVisible = !syncVisible; loadProgress(true); }"><RefreshCw /> Sync Data</Button>
                <Button variant="destructive" size="sm" @click="deleteAll"><Trash2 /> Hapus Semua</Button>
            </template>
        </PageHeader>
        <div class="space-y-4">
            <Card v-if="syncVisible" class="p-4">
                <div class="flex flex-wrap items-center gap-2">
                    <b class="text-sm">Sync Progress</b>
                    <span v-if="syncLog" :class="`inline-flex items-center rounded-md border px-2 py-0.5 text-xs font-medium ${statusClass(syncLog.status)}`">{{ statusLabel(syncLog.status) }}</span>
                    <span class="ml-auto flex gap-1">
                        <Button v-if="syncLog?.is_running || syncLog?.can_stop" variant="outline" size="sm" @click="stopSync">Cancel</Button>
                        <Button v-if="showReset" variant="outline" size="sm" @click="resetSync">Reset</Button>
                        <Button v-if="!syncLog?.is_running" variant="outline" size="sm" :disabled="syncStarting" title="Download saja dari Kemkes, tanpa import ke DB" @click="triggerSync('/izin-edars/sync/download')"><Download /> Download</Button>
                        <Button v-if="!syncLog?.is_running" size="sm" :disabled="syncStarting" title="Download dari Kemkes lalu import ke DB" @click="triggerSync()"><RefreshCw /> Download Sync</Button>
                    </span>
                </div>
                <div class="mt-3 flex items-center justify-between text-xs text-muted-foreground">
                    <span>{{ syncText }}</span>
                    <b>{{ syncPct }}%</b>
                </div>
                <div v-if="(syncLog?.total_expected ?? 0) > 0" class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-muted-foreground">
                    <span><b class="text-foreground">{{ fmtNum(syncLog.total_imported) }}</b> / {{ fmtNum(syncLog.total_expected) }} baris</span>
                    <span v-if="(syncLog?.remaining ?? 0) > 0">sisa {{ fmtNum(syncLog.remaining) }} baris</span>
                    <span v-if="syncLog?.eta_seconds !== null && syncLog?.eta_seconds !== undefined">estimasi {{ syncLog.eta_human }}</span>
                </div>
                <div class="mt-1 h-5 overflow-hidden rounded-full bg-slate-100">
                    <div
                        class="flex h-full items-center justify-center text-[11px] font-semibold text-white transition-all"
                        :class="syncLog?.status === 'downloading' ? 'bg-primary' : 'bg-primary/70'"
                        :style="{ width: `${syncPct}%` }"
                    >
                        {{ syncPct }}%
                    </div>
                </div>
                <div v-if="syncCats.length" class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                    <div v-for="c in syncCats" :key="c.name" class="rounded-xl border bg-white p-3 text-center shadow-sm">
                        <p class="text-sm font-bold">{{ c.name }}</p>
                        <span :class="`mb-1 inline-flex items-center rounded-md border px-2 py-0.5 text-xs font-medium ${statusClass(c.status)}`">{{ statusLabel(c.status) }}</span>
                        <p v-if="c.size" class="text-xs text-muted-foreground">{{ fileSize(c.size) }}</p>
                        <p v-else-if="c.status === 'downloading'" class="text-xs text-muted-foreground">{{ fileSize(c.downloaded_bytes ?? 0) }}{{ c.expected_bytes ? ' / ' + fileSize(c.expected_bytes) : '' }}</p>
                        <p v-else-if="c.imported" class="text-xs text-muted-foreground">{{ c.imported }}{{ c.total ? ' / ' + c.total : '' }} baris</p>
                        <p v-else-if="c.status === 'importing'" class="text-xs text-muted-foreground">
                            <span v-if="c.processed && c.total">memindai {{ c.processed }} / {{ c.total }} baris…</span>
                            <span v-else>memindai file…</span>
                        </p>
                        <p v-if="c.error" class="text-xs text-red-600">{{ String(c.error).substring(0, 80) }}</p>
                    </div>
                </div>
                <p v-if="syncLog?.error || syncLog?.message" class="mt-2 text-xs text-muted-foreground">{{ syncLog.error || syncLog.message }}</p>
            </Card>

            <Card v-if="filesVisible" class="p-4">
                <div class="flex items-center justify-between gap-2">
                    <b class="text-sm">File Excel Tersimpan</b>
                    <div class="flex items-center gap-1">
                        <Button variant="outline" size="sm" @click="importStoredFiles()"><FileSpreadsheet /> Import ke DB</Button>
                        <Button variant="ghost" size="sm" @click="filesVisible = false"><X /></Button>
                    </div>
                </div>
                <div class="mt-2 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                    <div v-for="fl in files" :key="fl.kategori" class="rounded-xl border bg-white p-3 text-center shadow-sm">
                        <span :class="`inline-flex items-center rounded-md border px-2 py-0.5 text-xs font-bold ${katClass(fl.kategori)}`">{{ fl.kategori }}</span>
                        <CheckCircle2 v-if="fl.exists" class="mx-auto my-2 size-8 text-green-600" />
                        <XCircle v-else class="mx-auto my-2 size-8 text-red-500" />
                        <p class="text-xs font-bold" :class="fl.exists ? 'text-green-700' : 'text-red-600'">{{ fl.exists ? (fl.size_human ?? fileSize(fl.size)) : 'Tidak ada' }}</p>
                        <p class="truncate text-xs text-muted-foreground">{{ fl.file ?? '' }}</p>
                        <p v-if="fl.exists" class="text-xs text-muted-foreground">Diunduh: {{ fl.modified_human ?? '-' }}</p>
                        <div v-if="fl.exists" class="mt-2 flex justify-center gap-1">
                            <Button variant="outline" size="sm" title="Import file ini ke DB (tanpa download ulang)" @click="importStoredFiles(fl.kategori)"><FileSpreadsheet /></Button>
                            <Button variant="outline" size="sm" title="Download file" @click="downloadFile(fl.kategori)"><Download /></Button>
                            <Button variant="outline" size="sm" title="Hapus file" @click="deleteFile(fl.kategori)"><Trash2 /></Button>
                        </div>
                    </div>
                </div>
            </Card>

            <TableToolbar v-model="searchBox" placeholder="Cari nomor izin, merk, pendaftar..." :active-count="activeCount" grid-class="grid gap-3 md:grid-cols-2 xl:grid-cols-4" @search="(v) => query.setSearch(v, 400)" @reset="resetFilter">
                <Button variant="outline" size="sm" @click="query.fetch()"><RefreshCw /> Segarkan</Button>
                <template #filters>
                    <FormField label="Kategori">
                        <SearchableSelect :model-value="kategoriBox" :options="kategoriOptions" placeholder="Semua Kategori" @update:model-value="onKategori" />
                    </FormField>
                    <FormField label="Pendaftar">
                        <SearchableSelect :model-value="pendaftarBox" :options="pendaftarOptions" :loading="loadingPendaftar" placeholder="Semua Pendaftar" search-placeholder="Ketik nama pendaftar..." @update:model-value="onPendaftar" @search="searchPendaftar" />
                    </FormField>
                    <FormField label="Pabrik">
                        <SearchableSelect :model-value="pabrikBox" :options="pabrikOptions" :loading="loadingPabrik" placeholder="Semua Pabrik" search-placeholder="Ketik nama pabrik..." @update:model-value="onPabrik" @search="searchPabrik" />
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
                empty-title="Izin edar tidak ditemukan"
                empty-message="Ubah filter atau kata kunci."
                @update:page="query.setPage"
                @update:per-page="query.setPerPage"
                @row-click="openDetail"
            >
                <template #cell-kategori="{ row }"><span :class="`inline-flex items-center rounded-md border px-2 py-0.5 text-xs font-bold ${katClass(row.kategori)}`">{{ row.kategori }}</span></template>
                <template #cell-nomor_izin_edar="{ row }"><b>{{ row.nomor_izin_edar }}</b></template>
                <template #cell-tgl_terbit="{ row }">{{ formatDateDMY(row.tgl_terbit) }}</template>
                <template #cell-tgl_exp="{ row }"><span :class="expClass(row.tgl_exp)">{{ formatDateDMY(row.tgl_exp) }}</span></template>
                <template #cell-merk="{ row }">{{ row.merk ?? '-' }}</template>
                <template #cell-jenis_produk="{ row }">{{ row.jenis_produk ?? '-' }}</template>
                <template #cell-pendaftar="{ row }">{{ row.pendaftar ?? '-' }}</template>
                <template #cell-pabrik="{ row }">{{ row.pabrik ?? '-' }}</template>
                <template #actions="{ row }">
                    <div class="flex justify-end gap-1" @click.stop>
                        <Button variant="ghost" size="sm" title="Detail" @click="openDetail(row)"><Eye /></Button>
                        <Button variant="ghost" size="sm" title="Copy ke AKL" @click="openCopy(row)"><Share /></Button>
                        <Button variant="ghost" size="sm" title="Copy text" @click="copyRowFull(row)"><Copy /></Button>
                    </div>
                </template>
            </DataTable>

            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs text-muted-foreground">Hapus per kategori:</span>
                <Button v-for="k in kategoriList" :key="k" variant="outline" size="sm" @click="deleteKategori(k)"><Trash2 /> {{ k }}</Button>
            </div>
        </div>

        <AppModal v-model:open="detailOpen" :title="`Izin Edar ${detail?.nomor_izin_edar ?? ''}`" size="lg" persistent>
            <div v-if="detailLoading" class="space-y-2">
                <div v-for="n in 8" :key="n" class="h-4 animate-pulse rounded bg-slate-100" />
            </div>
            <div v-else class="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
                <div v-for="item in detailPairs()" :key="item.label" class="flex items-start justify-between gap-2 py-0.5">
                    <p class="min-w-0"><b>{{ item.label }}:</b> {{ item.value }}</p>
                    <CopyButton v-if="item.value && item.value !== '-'" :text="item.copy" :label="item.label" />
                </div>
            </div>
            <template #footer>
                <Button variant="ghost" @click="detailOpen = false">Tutup</Button>
                <Button variant="outline" @click="copyRowFull(detail)"><Copy /> Salin Detail</Button>
                <Button variant="outline" @click="() => { detailOpen = false; openCopy(detail); }"><Share /> Copy ke AKL</Button>
            </template>
        </AppModal>

        <AppModal v-model:open="copyOpen" title="Copy ke AKL" size="md" persistent>
            <div class="rounded-md border border-sky-200 bg-sky-50 p-2 text-xs">
                Data ini akan dibuat sebagai <b>baris baru di tabel AKL</b> (tanpa lampiran).
                Kunci duplikat: <b>Reg No + Tgl Expired</b> — kalau pasangan itu sudah ada di AKL, copy ditolak.
            </div>
            <div class="mt-2 space-y-1 text-sm">
                <p class="flex items-center gap-1"><b>Reg No:</b> {{ copyRow?.nomor_izin_edar }} <CopyButton v-if="copyRow?.nomor_izin_edar" :text="copyRow.nomor_izin_edar" label="Reg No" /></p>
                <p><b>Nama:</b> {{ copyRow?.merk ?? copyRow?.jenis_produk }}</p>
                <p><b>Vendor:</b> {{ copyRow?.pendaftar ?? copyRow?.pabrik }}</p>
                <p><b>Berlaku Dari:</b> {{ formatDateDMY(copyRow?.tgl_terbit) }}</p>
                <p><b>Expired:</b> {{ formatDateDMY(copyRow?.tgl_exp) }}</p>
            </div>
            <p v-if="copyMsg" class="mt-2 rounded p-2 text-xs" :class="copyOk ? 'bg-green-50 text-green-700' : 'bg-red-50 text-red-700'">{{ copyMsg }}</p>
            <template #footer>
                <Button variant="ghost" @click="copyOpen = false">Batal</Button>
                <Button :disabled="copying" @click="doCopy"><Save /> Simpan ke AKL</Button>
            </template>
        </AppModal>

        <AppModal v-model:open="uploadOpen" title="Upload File Excel" size="md" :persistent="uploading">
            <div class="space-y-3">
                <FormField label="Kategori" required>
                    <div class="flex flex-wrap gap-2">
                        <Button v-for="k in ['AKD', 'AKL', 'PKD', 'PKL']" :key="k" :variant="uploadKategori === k ? 'default' : 'outline'" size="sm" :disabled="uploading" @click="uploadKategori = k">{{ k }}</Button>
                    </div>
                </FormField>
                <FormField label="File (.xlsx, maks 200MB)" required>
                    <div
                        class="rounded-lg border-2 border-dashed p-6 text-center text-sm"
                        :class="[uploadName ? 'border-green-300 bg-green-50/50' : 'border-slate-200 hover:border-slate-300', uploading ? 'cursor-not-allowed opacity-60' : 'cursor-pointer']"
                        @click="() => { if (!uploading) uploadFile?.click(); }"
                        @dragover.prevent
                        @drop="onDrop"
                    >
                        <input ref="uploadFile" type="file" accept=".xlsx" class="hidden" @change="onPickFile" @click.stop />
                        <Upload class="mx-auto mb-1 size-6 text-muted-foreground" />
                        <p v-if="uploadName"><b>{{ uploadName }}</b> ({{ uploadSize }})</p>
                        <p v-else class="text-muted-foreground">Klik atau seret file ke sini</p>
                    </div>
                </FormField>
                <div v-if="uploading || uploadPct > 0" class="space-y-1">
                    <div class="h-2 overflow-hidden rounded bg-slate-100">
                        <div class="h-full bg-primary transition-all" :style="{ width: `${uploadPct}%` }" />
                    </div>
                    <p class="text-xs text-muted-foreground">{{ uploadPct }}% — {{ uploadText }}</p>
                </div>
                <div v-if="uploadDone" class="rounded-lg border p-3 text-xs" :class="uploadFailed.length ? 'border-red-200 bg-red-50/50' : 'border-green-200 bg-green-50/50'">
                    <p class="text-sm font-bold">{{ uploadFailed.length ? 'Ringkasan: ada batch gagal' : 'Ringkasan: semua berhasil' }}</p>
                    <p class="mt-1 text-muted-foreground">
                        Total {{ uploadTotalRows }} baris ({{ uploadKategori }}) — berhasil {{ uploadImported }}, gagal {{ uploadFailed.reduce((a, f) => a + f.count, 0) }} baris dalam {{ uploadFailed.length }} batch.
                    </p>
                    <div v-if="uploadFailed.length" class="mt-2 space-y-1">
                        <div v-for="f in uploadFailed" :key="f.batchNo" class="flex items-center justify-between gap-2 rounded-md border border-red-200 bg-white px-2 py-1.5">
                            <div class="min-w-0">
                                <p class="font-bold">Batch {{ f.batchNo }} <span class="font-normal text-muted-foreground">(baris {{ f.from }}–{{ f.to }})</span> <span v-if="f.status" class="ml-1 rounded bg-red-100 px-1.5 py-0.5 font-mono">{{ f.status }}</span></p>
                                <p class="truncate text-muted-foreground" :title="f.message">{{ f.message }}</p>
                            </div>
                            <Button variant="outline" size="sm" :disabled="uploading || retrying" @click="retrySingle(f.batchNo)"><RefreshCw /> Retry</Button>
                        </div>
                    </div>
                </div>
            </div>
            <template #footer>
                <Button variant="ghost" :disabled="uploading" @click="uploadOpen = false">Tutup</Button>
                <Button v-if="uploading" variant="outline" @click="cancelUpload">Batalkan</Button>
                <Button v-if="uploadDone && uploadFailed.length" :disabled="uploading || retrying" @click="retryFailed"><RefreshCw /> Retry gagal ({{ uploadFailed.length }})</Button>
                <Button v-else :disabled="uploading || retrying || !uploadKategori || !uploadName" @click="doUpload"><Upload /> Parse &amp; Import</Button>
            </template>
        </AppModal>
    </AppLayout>
</template>
