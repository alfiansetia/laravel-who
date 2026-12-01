<script setup>
import { computed, reactive, ref } from 'vue';
import { ArrowLeftRight, Copy, Download, Eraser, Trash2, Upload, WandSparkles } from '@lucide/vue';
import AppLayout from '@/components/AppLayout.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import DataTable from '@/components/DataTable.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import Button from '@/components/ui/Button.vue';
import Card from '@/components/ui/Card.vue';
import Input from '@/components/ui/Input.vue';
import Textarea from '@/components/ui/Textarea.vue';
import { useBlock } from '@/composables/useBlock';
import { useConfirm } from '@/composables/useConfirm';
import { useToast } from '@/composables/useToast';
import { buildCompare, countDuplicates, matrixToTable, parseDelimited } from '@/lib/compare';
import { copyRows, downloadCsv } from '@/lib/export';
import { getSheetMatrix, loadExcelWorkbook, workbookSheetNames } from '@/lib/excel';

const props = defineProps({
    title: { type: String, default: 'Banding Tabel' },
});

const toast = useToast();
const { confirm } = useConfirm();
const { withBlock } = useBlock();

const PER_PAGE_OPTIONS = [10, 25, 50, 100];

let seq = 0;

function makeDataset(label) {
    return reactive({
        name: label,
        headers: [],
        rows: [],
        keyCol: '',
        search: '',
        page: 1,
        perPage: 10,
        fileLabel: '',
        pasteText: '',
        sheetNames: [],
        sheet: '',
        workbook: null,
        loading: false,
        dupCount: 0,
    });
}

// reactive (bukan ref) supaya aman dioper ke fungsi dari template.
const dsA = makeDataset('Tabel A');
const dsB = makeDataset('Tabel B');

const ignoreCase = ref(true);
const trimSpace = ref(true);
const resultSearch = ref('');
const resultStatus = ref('all');
const resultPage = ref(1);
const resultPerPage = ref(25);

const fileAEl = ref(null);
const fileBEl = ref(null);

function keyOpts() {
    return { ignoreCase: ignoreCase.value, trim: trimSpace.value };
}

// ---------- Muat data ----------

function applyMatrix(ds, matrix, sourceLabel) {
    if (!matrix || matrix.length < 2) {
        toast.warning('Berkas tidak ada baris data (butuh header + minimal 1 baris).');
        return;
    }
    const { headers, rows } = matrixToTable(matrix);
    ds.headers = headers;
    ds.rows = rows.map((r) => ({ ...r, _id: ++seq }));
    ds.page = 1;
    if (!ds.keyCol || !headers.includes(ds.keyCol)) {
        ds.keyCol = headers[0] ?? '';
    }
    ds.dupCount = countDuplicates(ds.rows, ds.keyCol, keyOpts());
    ds.fileLabel = sourceLabel;
    ds.pasteText = '';
    toast.success(`${rows.length.toLocaleString('id-ID')} baris dimuat ke ${ds.name}.`);
}

async function handleFile(ds, file) {
    if (!file) {
        return;
    }
    const name = file.name ?? 'berkas';
    const lower = name.toLowerCase();
    ds.loading = true;
    await withBlock(async () => {
        try {
            if (lower.endsWith('.csv') || lower.endsWith('.txt') || lower.endsWith('.tsv')) {
                const text = await file.text();
                ds.workbook = null;
                ds.sheetNames = [];
                ds.sheet = '';
                applyMatrix(ds, parseDelimited(text), `${name}`);
            } else {
                const buffer = await file.arrayBuffer();
                let wb;
                try {
                    wb = await loadExcelWorkbook(buffer);
                } catch {
                    toast.error(`File ${name} tidak bisa dibaca. Untuk .xls lama, simpan dulu sebagai .xlsx atau .csv lewat Excel.`);
                    return;
                }
                const names = workbookSheetNames(wb);
                if (names.length === 0) {
                    toast.warning(`File ${name} tidak berisi sheet.`);
                    return;
                }
                ds.workbook = wb;
                ds.sheetNames = names;
                ds.sheet = names[0];
                applyMatrix(ds, await getSheetMatrix(wb, names[0]), `${name} · ${names[0]}`);
            }
        } catch (e) {
            toast.error(e?.message ?? 'Gagal membaca berkas.');
        } finally {
            ds.loading = false;
        }
    });
}

async function changeSheet(ds, sheetName) {
    if (!ds.workbook || !sheetName) {
        return;
    }
    ds.loading = true;
    await withBlock(async () => {
        try {
            const matrix = await getSheetMatrix(ds.workbook, sheetName);
            if (!matrix || matrix.length < 2) {
                toast.warning(`Sheet ${sheetName} tidak ada baris data.`);
                return;
            }
            const { headers, rows } = matrixToTable(matrix);
            ds.headers = headers;
            ds.rows = rows.map((r) => ({ ...r, _id: ++seq }));
            ds.page = 1;
            if (!ds.keyCol || !headers.includes(ds.keyCol)) {
                ds.keyCol = headers[0] ?? '';
            }
            ds.dupCount = countDuplicates(ds.rows, ds.keyCol, keyOpts());
            ds.sheet = sheetName;
            const base = ds.fileLabel.split(' · ')[0];
            ds.fileLabel = `${base} · ${sheetName}`;
            toast.success(`${rows.length.toLocaleString('id-ID')} baris dimuat dari sheet ${sheetName}.`);
        } catch (e) {
            toast.error(e?.message ?? 'Gagal membaca sheet.');
        } finally {
            ds.loading = false;
        }
    });
}

function importPaste(ds) {
    const text = ds.pasteText.replace(/\r/g, '');
    if (!text.trim()) {
        toast.warning(`Tempelan ${ds.name} masih kosong.`);
        return;
    }
    const matrix = parseDelimited(text);
    if (matrix.length < 1) {
        toast.warning('Tidak ada baris valid pada tempelan.');
        return;
    }
    ds.workbook = null;
    ds.sheetNames = [];
    ds.sheet = '';
    applyMatrix(ds, matrix, 'Tempelan manual');
}

function clearDataset(ds) {
    ds.headers = [];
    ds.rows = [];
    ds.keyCol = '';
    ds.search = '';
    ds.page = 1;
    ds.fileLabel = '';
    ds.pasteText = '';
    ds.sheetNames = [];
    ds.sheet = '';
    ds.workbook = null;
    ds.dupCount = 0;
}

function onFilePick(ds, e) {
    handleFile(ds, e.target.files?.[0]);
    e.target.value = '';
}

// ---------- Tampil per tabel ----------

function keyOptions(ds) {
    return ds.headers.map((h) => ({ label: h, value: h }));
}

function datasetColumns(ds) {
    return ds.headers.map((h) => ({
        key: h,
        label: h,
        mono: h === ds.keyCol,
    }));
}

function filteredRows(ds) {
    const q = ds.search.trim().toLowerCase();
    if (!q) {
        return ds.rows;
    }
    return ds.rows.filter((row) => ds.headers.some((h) => String(row[h] ?? '').toLowerCase().includes(q)));
}

function totalPagesOf(ds) {
    return Math.max(1, Math.ceil(filteredRows(ds).length / ds.perPage));
}

function pagedRows(ds) {
    const all = filteredRows(ds);
    if (ds.page > totalPagesOf(ds)) {
        ds.page = totalPagesOf(ds);
    }
    const start = (ds.page - 1) * ds.perPage;
    return all.slice(start, start + ds.perPage);
}

// ---------- Pembanding ----------

const canCompare = computed(() => dsA.rows.length > 0 && dsB.rows.length > 0 && dsA.keyCol && dsB.keyCol);

const compareRows = computed(() => {
    if (!canCompare.value) {
        return [];
    }
    return buildCompare({
        rowsA: dsA.rows,
        keyA: dsA.keyCol,
        headersA: [...dsA.headers],
        rowsB: dsB.rows,
        keyB: dsB.keyCol,
        headersB: [...dsB.headers],
        ignoreCase: ignoreCase.value,
        trimSpace: trimSpace.value,
    }).map((r, i) => ({ ...r, id: i + 1, no: i + 1 }));
});

const statusOptions = computed(() => [
    { label: 'Semua status', value: 'all' },
    { label: 'Ada di keduanya', value: 'sama' },
    { label: `Hanya di ${dsA.name || 'A'}`, value: 'hanya_a' },
    { label: `Hanya di ${dsB.name || 'B'}`, value: 'hanya_b' },
]);

const resultFiltered = computed(() => {
    const q = resultSearch.value.trim().toLowerCase();
    return compareRows.value.filter((r) => {
        if (resultStatus.value !== 'all' && r.status !== resultStatus.value) {
            return false;
        }
        if (!q) {
            return true;
        }
        return [r.kunci, r.detailA, r.detailB].some((v) => String(v ?? '').toLowerCase().includes(q));
    });
});

const resultTotalPages = computed(() => Math.max(1, Math.ceil(resultFiltered.value.length / resultPerPage.value)));

const resultPaged = computed(() => {
    const safe = Math.min(resultPage.value, resultTotalPages.value);
    const start = (safe - 1) * resultPerPage.value;
    return resultFiltered.value.slice(start, start + resultPerPage.value);
});

const stats = computed(() => {
    const sama = compareRows.value.filter((r) => r.status === 'sama').length;
    const hanyaA = compareRows.value.filter((r) => r.status === 'hanya_a').length;
    const hanyaB = compareRows.value.filter((r) => r.status === 'hanya_b').length;
    return {
        totalA: dsA.rows.length,
        totalB: dsB.rows.length,
        sama,
        hanyaA,
        hanyaB,
    };
});

const resultColumns = computed(() => [
    { key: 'no', label: 'No', align: 'center', width: '3.5rem' },
    { key: 'kunci', label: 'Kunci', mono: true },
    { key: 'status', label: 'Status', align: 'center' },
    { key: 'detailA', label: `Isi ${dsA.name || 'A'}`, wrap: true },
    { key: 'detailB', label: `Isi ${dsB.name || 'B'}`, wrap: true },
]);

const activeResultFilters = computed(() => (resultStatus.value !== 'all' ? 1 : 0));

function statusLabel(s) {
    if (s === 'sama') {
        return 'Ada di keduanya';
    }
    if (s === 'hanya_a') {
        return `Hanya di ${dsA.name || 'A'}`;
    }
    return `Hanya di ${dsB.name || 'B'}`;
}

function statusTone(s) {
    if (s === 'sama') {
        return 'success';
    }
    if (s === 'hanya_a') {
        return 'warning';
    }
    return 'danger';
}

function resetResultFilter() {
    resultSearch.value = '';
    resultStatus.value = 'all';
    resultPage.value = 1;
}

function swapDatasets() {
    const tmp = {
        name: dsA.name, headers: [...dsA.headers], rows: [...dsA.rows], keyCol: dsA.keyCol,
        fileLabel: dsA.fileLabel, sheetNames: [...dsA.sheetNames], sheet: dsA.sheet, workbook: dsA.workbook, dupCount: dsA.dupCount,
    };
    dsA.name = dsB.name;
    dsA.headers = [...dsB.headers];
    dsA.rows = [...dsB.rows];
    dsA.keyCol = dsB.keyCol;
    dsA.fileLabel = dsB.fileLabel;
    dsA.sheetNames = [...dsB.sheetNames];
    dsA.sheet = dsB.sheet;
    dsA.workbook = dsB.workbook;
    dsA.dupCount = dsB.dupCount;
    dsB.name = tmp.name;
    dsB.headers = [...tmp.headers];
    dsB.rows = [...tmp.rows];
    dsB.keyCol = tmp.keyCol;
    dsB.fileLabel = tmp.fileLabel;
    dsB.sheetNames = [...tmp.sheetNames];
    dsB.sheet = tmp.sheet;
    dsB.workbook = tmp.workbook;
    dsB.dupCount = tmp.dupCount;
    dsA.page = 1;
    dsB.page = 1;
    resultPage.value = 1;
    toast.info('Tabel A dan B ditukar.');
}

function loadSample() {
    const mk = (headers, keys, prefix) => keys.map((k) => {
        seq += 1;
        const obj = { _id: seq };
        headers.forEach((h, i) => {
            obj[h] = i === 0 ? k : `${prefix} ${k}-${i}`;
        });
        return obj;
    });
    dsA.headers = ['Kode', 'Nama'];
    dsA.keyCol = 'Kode';
    dsA.rows = mk(['Kode', 'Nama'], ['BRG001', 'BRG002', 'BRG003', 'BRG004'], 'Produk');
    dsA.fileLabel = 'Contoh A';
    dsA.page = 1;
    dsA.dupCount = 0;
    dsB.headers = ['SKU', 'Deskripsi'];
    dsB.keyCol = 'SKU';
    dsB.rows = mk(['SKU', 'Deskripsi'], ['BRG003', 'BRG004', 'BRG005', 'brg006'], 'Item');
    dsB.fileLabel = 'Contoh B';
    dsB.page = 1;
    dsB.dupCount = 0;
    resultPage.value = 1;
    toast.info('Contoh dimuat. BRG003 dan BRG004 ada di keduanya, sisanya selisih.');
}

async function clearAll() {
    const ok = await confirm({
        title: 'Kosongkan semua tabel?',
        message: 'Tabel A, Tabel B, dan hasil perbandingan dihapus.',
        confirmText: 'Ya, kosongkan',
        tone: 'destructive',
    });
    if (!ok) {
        return;
    }
    clearDataset(dsA);
    clearDataset(dsB);
    dsA.name = 'Tabel A';
    dsB.name = 'Tabel B';
    resetResultFilter();
    toast.success('Semua tabel dikosongkan.');
}

function onCopyResult() {
    copyRows(resultFiltered.value, ['kunci', 'status', 'detailA', 'detailB'], 'hasil banding');
}

function onDownloadResult() {
    downloadCsv('hasil-banding-tabel.csv', resultFiltered.value, ['kunci', 'status', 'detailA', 'detailB']);
}
</script>

<template>
    <AppLayout>
        <PageHeader :title="props.title">
            <template #actions>
                <Button variant="outline" size="sm" @click="loadSample"><WandSparkles /> Contoh</Button>
                <Button variant="outline" size="sm" :disabled="resultFiltered.length === 0" @click="onCopyResult"><Copy /> Salin Hasil</Button>
                <Button variant="outline" size="sm" :disabled="resultFiltered.length === 0" @click="onDownloadResult"><Download /> CSV</Button>
                <Button variant="destructive" size="sm" :disabled="stats.totalA === 0 && stats.totalB === 0" @click="clearAll"><Eraser /> Kosongkan</Button>
            </template>
        </PageHeader>

        <div class="space-y-4">
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                <Card class="p-3">
                    <p class="text-xs text-muted-foreground">Baris {{ dsA.name || 'A' }}</p>
                    <p class="text-xl font-semibold tabular-nums">{{ stats.totalA.toLocaleString('id-ID') }}</p>
                </Card>
                <Card class="p-3">
                    <p class="text-xs text-muted-foreground">Baris {{ dsB.name || 'B' }}</p>
                    <p class="text-xl font-semibold tabular-nums">{{ stats.totalB.toLocaleString('id-ID') }}</p>
                </Card>
                <Card class="p-3">
                    <p class="text-xs text-muted-foreground">Ada di keduanya</p>
                    <p class="text-xl font-semibold tabular-nums text-green-700">{{ stats.sama.toLocaleString('id-ID') }}</p>
                </Card>
                <Card class="p-3">
                    <p class="text-xs text-muted-foreground">Hanya di {{ dsA.name || 'A' }}</p>
                    <p class="text-xl font-semibold tabular-nums text-amber-700">{{ stats.hanyaA.toLocaleString('id-ID') }}</p>
                </Card>
                <Card class="p-3">
                    <p class="text-xs text-muted-foreground">Hanya di {{ dsB.name || 'B' }}</p>
                    <p class="text-xl font-semibold tabular-nums text-red-700">{{ stats.hanyaB.toLocaleString('id-ID') }}</p>
                </Card>
            </div>

            <Card class="p-4">
                <div class="grid items-end gap-3 md:grid-cols-[1fr_1fr_auto]">
                    <FormField :label="`Kolom kunci ${dsA.name || 'A'}`" hint="Nilai kolom ini yang dicocokkan ke tabel seberang">
                        <SearchableSelect v-model="dsA.keyCol" :options="keyOptions(dsA)" placeholder="Pilih kolom kunci..." :clearable="false" :disabled="dsA.headers.length === 0" />
                    </FormField>
                    <FormField :label="`Kolom kunci ${dsB.name || 'B'}`" hint="Nama kolom boleh beda, yang penting isinya sebanding">
                        <SearchableSelect v-model="dsB.keyCol" :options="keyOptions(dsB)" placeholder="Pilih kolom kunci..." :clearable="false" :disabled="dsB.headers.length === 0" />
                    </FormField>
                    <div class="flex flex-wrap items-center gap-2 pb-1">
                        <Button variant="outline" size="sm" @click="swapDatasets"><ArrowLeftRight /> Tukar A-B</Button>
                    </div>
                </div>
                <div class="mt-3 flex flex-wrap items-center gap-4 text-sm">
                    <label class="flex cursor-pointer items-center gap-2">
                        <input v-model="ignoreCase" type="checkbox" class="size-4 accent-slate-900" />
                        Abaikan huruf besar/kecil
                    </label>
                    <label class="flex cursor-pointer items-center gap-2">
                        <input v-model="trimSpace" type="checkbox" class="size-4 accent-slate-900" />
                        Rapikan spasi berlebih
                    </label>
                    <span v-if="!canCompare" class="text-xs text-muted-foreground">Muat kedua tabel dan pilih kolom kunci untuk melihat hasil.</span>
                </div>
            </Card>

            <div class="grid items-start gap-4 xl:grid-cols-2">
                <!-- Tabel A -->
                <Card class="p-4">
                    <div class="flex flex-wrap items-center gap-2">
                        <Input v-model="dsA.name" class="h-9 max-w-44 font-semibold" maxlength="30" />
                        <span v-if="dsA.rows.length > 0" class="rounded-full bg-primary/10 px-2.5 py-1 text-xs font-semibold tabular-nums text-primary">
                            {{ dsA.rows.length.toLocaleString('id-ID') }} baris
                        </span>
                        <span class="ml-auto flex gap-1">
                            <Button variant="outline" size="sm" :disabled="dsA.loading" @click="fileAEl?.click()"><Upload /> File Excel/CSV</Button>
                            <Button variant="ghost" size="sm" :disabled="dsA.rows.length === 0" @click="clearDataset(dsA)"><Trash2 /></Button>
                        </span>
                    </div>
                    <p v-if="dsA.fileLabel" class="mt-1 truncate text-xs text-muted-foreground" :title="dsA.fileLabel">Sumber: {{ dsA.fileLabel }}</p>

                    <div class="mt-3 grid gap-3">
                        <FormField v-if="dsA.sheetNames.length > 1" label="Sheet Excel">
                            <SearchableSelect :model-value="dsA.sheet" :options="dsA.sheetNames.map((s) => ({ label: s, value: s }))" placeholder="Pilih sheet..." :clearable="false" @update:model-value="changeSheet(dsA, $event)" />
                        </FormField>
                        <FormField label="Atau tempel dari Excel" hint="Blok sel di Excel → salin (Ctrl+C) → tempel (Ctrl+V) di sini. Baris pertama = header.">
                            <Textarea v-model="dsA.pasteText" rows="3" placeholder="Tempel di sini lalu klik Impor Tempelan..." class="flex-1 font-mono text-xs" />
                        </FormField>
                        <div class="flex flex-wrap gap-2">
                            <Button size="sm" variant="secondary" :disabled="!dsA.pasteText.trim()" @click="importPaste(dsA)">Impor Tempelan</Button>
                        </div>
                    </div>

                    <div class="mt-3">
                        <Input v-model="dsA.search" type="search" placeholder="Cari di tabel ini..." class="h-9 max-w-xs" />
                    </div>
                    <div class="mt-2">
                        <DataTable
                            :columns="datasetColumns(dsA)"
                            :rows="pagedRows(dsA)"
                            :loading="dsA.loading"
                            :page="dsA.page"
                            :total-pages="totalPagesOf(dsA)"
                            :total="filteredRows(dsA).length"
                            :per-page="dsA.perPage"
                            :per-page-options="PER_PAGE_OPTIONS"
                            row-key="_id"
                            empty-title="Tabel A kosong"
                            empty-message="Pilih file Excel/CSV atau tempel dari Excel."
                            @update:page="dsA.page = $event"
                            @update:per-page="dsA.perPage = Number($event); dsA.page = 1"
                        />
                        <p v-if="dsA.dupCount > 0" class="mt-1 text-xs text-amber-700">{{ dsA.dupCount.toLocaleString('id-ID') }} kunci ganda, perbandingan memakai baris pertama tiap kunci.</p>
                    </div>
                    <input ref="fileAEl" type="file" accept=".xlsx,.xls,.csv,.txt,.tsv" class="hidden" @change="onFilePick(dsA, $event)" />
                </Card>

                <!-- Tabel B -->
                <Card class="p-4">
                    <div class="flex flex-wrap items-center gap-2">
                        <Input v-model="dsB.name" class="h-9 max-w-44 font-semibold" maxlength="30" />
                        <span v-if="dsB.rows.length > 0" class="rounded-full bg-primary/10 px-2.5 py-1 text-xs font-semibold tabular-nums text-primary">
                            {{ dsB.rows.length.toLocaleString('id-ID') }} baris
                        </span>
                        <span class="ml-auto flex gap-1">
                            <Button variant="outline" size="sm" :disabled="dsB.loading" @click="fileBEl?.click()"><Upload /> File Excel/CSV</Button>
                            <Button variant="ghost" size="sm" :disabled="dsB.rows.length === 0" @click="clearDataset(dsB)"><Trash2 /></Button>
                        </span>
                    </div>
                    <p v-if="dsB.fileLabel" class="mt-1 truncate text-xs text-muted-foreground" :title="dsB.fileLabel">Sumber: {{ dsB.fileLabel }}</p>

                    <div class="mt-3 grid gap-3">
                        <FormField v-if="dsB.sheetNames.length > 1" label="Sheet Excel">
                            <SearchableSelect :model-value="dsB.sheet" :options="dsB.sheetNames.map((s) => ({ label: s, value: s }))" placeholder="Pilih sheet..." :clearable="false" @update:model-value="changeSheet(dsB, $event)" />
                        </FormField>
                        <FormField label="Atau tempel dari Excel" hint="Blok sel di Excel → salin (Ctrl+C) → tempel (Ctrl+V) di sini. Baris pertama = header.">
                            <Textarea v-model="dsB.pasteText" rows="3" placeholder="Tempel di sini lalu klik Impor Tempelan..." class="flex-1 font-mono text-xs" />
                        </FormField>
                        <div class="flex flex-wrap gap-2">
                            <Button size="sm" variant="secondary" :disabled="!dsB.pasteText.trim()" @click="importPaste(dsB)">Impor Tempelan</Button>
                        </div>
                    </div>

                    <div class="mt-3">
                        <Input v-model="dsB.search" type="search" placeholder="Cari di tabel ini..." class="h-9 max-w-xs" />
                    </div>
                    <div class="mt-2">
                        <DataTable
                            :columns="datasetColumns(dsB)"
                            :rows="pagedRows(dsB)"
                            :loading="dsB.loading"
                            :page="dsB.page"
                            :total-pages="totalPagesOf(dsB)"
                            :total="filteredRows(dsB).length"
                            :per-page="dsB.perPage"
                            :per-page-options="PER_PAGE_OPTIONS"
                            row-key="_id"
                            empty-title="Tabel B kosong"
                            empty-message="Pilih file Excel/CSV atau tempel dari Excel."
                            @update:page="dsB.page = $event"
                            @update:per-page="dsB.perPage = Number($event); dsB.page = 1"
                        />
                        <p v-if="dsB.dupCount > 0" class="mt-1 text-xs text-amber-700">{{ dsB.dupCount.toLocaleString('id-ID') }} kunci ganda, perbandingan memakai baris pertama tiap kunci.</p>
                    </div>
                    <input ref="fileBEl" type="file" accept=".xlsx,.xls,.csv,.txt,.tsv" class="hidden" @change="onFilePick(dsB, $event)" />
                </Card>
            </div>

            <Card class="p-4">
                <h2 class="text-sm font-semibold">Hasil Perbandingan</h2>
                <p class="mt-0.5 text-xs text-muted-foreground">Kunci yang sama tampil sebagai satu baris. Cari dan saring untuk melihat yang ada maupun yang tidak ada di tabel seberang.</p>
                <div class="mt-3">
                    <div class="mb-3 flex flex-wrap items-center gap-2">
                        <Input v-model="resultSearch" type="search" placeholder="Cari kunci atau isi baris..." class="h-9 max-w-xs" @update:model-value="resultPage = 1" />
                        <FormField class="min-w-52">
                            <SearchableSelect v-model="resultStatus" :options="statusOptions" placeholder="Semua status" :clearable="false" @update:model-value="resultPage = 1" />
                        </FormField>
                        <Button variant="ghost" size="sm" @click="resetResultFilter">Reset</Button>
                        <span v-if="activeResultFilters > 0" class="rounded-full bg-primary px-2 py-0.5 text-[11px] font-semibold text-primary-foreground">{{ activeResultFilters }} filter aktif</span>
                    </div>
                    <DataTable
                        :columns="resultColumns"
                        :rows="resultPaged"
                        :page="Math.min(resultPage, resultTotalPages)"
                        :total-pages="resultTotalPages"
                        :total="resultFiltered.length"
                        :per-page="resultPerPage"
                        :per-page-options="PER_PAGE_OPTIONS"
                        row-key="id"
                        empty-title="Belum ada hasil"
                        empty-message="Muat Tabel A dan Tabel B lalu pilih kolom kunci di atas."
                        @update:page="resultPage = $event"
                        @update:per-page="resultPerPage = Number($event); resultPage = 1"
                    >
                        <template #cell-status="{ row }">
                            <StatusBadge :status="statusTone(row.status)">{{ statusLabel(row.status) }}</StatusBadge>
                        </template>
                        <template #cell-kunci="{ row }">
                            <span class="font-mono text-xs font-semibold">{{ row.kunci }}</span>
                        </template>
                    </DataTable>
                </div>
            </Card>
        </div>

        <ConfirmDialog />
    </AppLayout>
</template>
