<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { ArrowLeft, Import, Save, Trash2 } from '@lucide/vue';
import AppLayout from '@/components/AppLayout.vue';
import PageHeader from '@/components/PageHeader.vue';
import DataTable from '@/components/DataTable.vue';
import FormField from '@/components/FormField.vue';
import FileInput from '@/components/FileInput.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Textarea from '@/components/ui/Textarea.vue';
import Card from '@/components/ui/Card.vue';
import { useClientTable } from '@/composables/useClientTable';
import { useToast } from '@/composables/useToast';
import { useBlock } from '@/composables/useBlock';
import { getSheetMatrix, loadExcelWorkbook } from '@/lib/excel';
import api from '@/lib/web';

const props = defineProps({
    title: { type: String, default: 'Import QC Lot' },
});

const toast = useToast();
const { withBlock } = useBlock();
const rows = ref([]);
const pickedFile = ref(null);
const textBox = ref('');
const table = useClientTable(null, { searchKeys: ['product', 'lot', 'ed', 'date', 'qc_by', 'qc_note'] });

function syncTable() {
    table.setRows([...rows.value]);
}

const columns = [
    { key: 'product', label: 'Product', mono: true },
    { key: 'lot', label: 'Lot', mono: true },
    { key: 'ed', label: 'ED', mono: true },
    { key: 'date', label: 'Date', mono: true },
    { key: 'qc_by', label: 'QC By' },
    { key: 'qc_note', label: 'Note', wrap: true, maxWidth: '220px' },
];

const searchBox = ref('');
function onSearchInput(e) {
    searchBox.value = e.target.value;
    table.setSearch(e.target.value);
}

function normalizeDate(v) {
    if (v instanceof Date) {
        const pad = (n) => String(n).padStart(2, '0');
        return `${v.getUTCFullYear()}-${pad(v.getUTCMonth() + 1)}-${pad(v.getUTCDate())}`;
    }
    const s = String(v ?? '').trim();
    if (/^\d{4}-\d{2}-\d{2}$/.test(s)) {
        return s;
    }
    let m = s.match(/^(\d{2})[-/](\d{2})[-/](\d{4})$/);
    if (m) {
        return `${m[3]}-${m[2]}-${m[1]}`;
    }
    const num = Number(s);
    if (s && !Number.isNaN(num) && num > 20000 && num < 80000) {
        const d = new Date(Math.round((num - 25569) * 86400 * 1000));
        return d.toISOString().slice(0, 10);
    }
    return s;
}

function cellText(v) {
    // Sel tanggal ExcelJS berupa Date; ED di sheet monitoring formatnya teks "2026.08".
    if (v instanceof Date) {
        return `${v.getUTCFullYear()}.${String(v.getUTCMonth() + 1).padStart(2, '0')}`;
    }
    return String(v ?? '').trim();
}

async function parseDelimitedFile(file) {
    const text = await file.text();
    const out = [];
    // CSV ringkas (koma/semicolon/tab): Product, Lot, Date, ED, QC By, Note.
    // Header di baris 1 dilewati bila bukan data.
    text.split(/\r?\n/).forEach((line, idx) => {
        if (!line.trim()) {
            return;
        }
        const c = line.split(/[\t;,]/);
        if (idx === 0 && /product/i.test(c[0] ?? '')) {
            return;
        }
        const product = (c[0] ?? '').trim();
        const lot = (c[1] ?? '').trim();
        const date = normalizeDate((c[2] ?? '').trim());
        if (!product || !lot || !/^\d{4}-\d{2}-\d{2}$/.test(date)) {
            return;
        }
        out.push({ product, lot, ed: (c[3] ?? '').trim(), date, qc_by: (c[4] ?? '').trim(), qc_note: (c[5] ?? '').trim() });
    });
    return out;
}

async function parseExcelFile(file) {
    const workbook = await loadExcelWorkbook(await file.arrayBuffer());
    const matrix = await getSheetMatrix(workbook, 0);
    const out = [];
    matrix.forEach((row, idx) => {
        // 3 baris header sheet monitoring: judul, header kolom, sub-header LOT/ED.
        // Kolom: [2] KODE ITEM, [4] LOT, [5] EXPIRED, [12] Tanggal, [13] Keterangan, [14] PIC.
        if (idx < 3) {
            return;
        }
        const product = cellText(row[2]);
        const lot = cellText(row[4]);
        const ed = cellText(row[5]);
        const date = normalizeDate(row[12]);
        if (!product || !lot || !ed || !/^\d{4}-\d{2}-\d{2}$/.test(date)) {
            return;
        }
        out.push({ product, lot, ed, date, qc_by: cellText(row[14]), qc_note: cellText(row[13]) });
    });
    return out;
}

async function onFilePicked(file) {
    if (!file) {
        return;
    }
    await withBlock(async () => {
        try {
            const out = file.name.toLowerCase().endsWith('.xlsx') ? await parseExcelFile(file) : await parseDelimitedFile(file);
            rows.value = out;
            syncTable();
            toast.success(`${out.length} baris dimuat dari file.`);
        } catch {
            toast.error('Gagal membaca file. Pakai .xlsx monitoring (Save As .xlsx bila masih .xls) atau simpan sebagai .csv dulu.');
        }
        pickedFile.value = null;
    });
}

function importText() {
    const out = [];
    textBox.value.split('\n').forEach((line, idx) => {
        const c = line.split('\t');
        if (c.length < 3) {
            return;
        }
        // Paste baris sheet monitoring Excel (>=15 kolom, 3 baris header) atau 6 kolom ringkas.
        const wide = c.length > 14;
        if (wide && idx < 3) {
            return;
        }
        const product = ((wide ? c[2] : c[0]) ?? '').trim();
        const lot = ((wide ? c[4] : c[1]) ?? '').trim();
        const date = normalizeDate((wide ? c[12] : c[2]) ?? '');
        if (!product || !lot || !/^\d{4}-\d{2}-\d{2}$/.test(date)) {
            return;
        }
        out.push({
            product,
            lot,
            ed: ((wide ? c[5] : c[3]) ?? '').trim(),
            date,
            qc_by: ((wide ? c[14] : c[4]) ?? '').trim(),
            qc_note: ((wide ? c[13] : c[5]) ?? '').trim(),
        });
    });
    rows.value = [...rows.value, ...out];
    syncTable();
    toast.success(`${out.length} baris ditambah dari teks.`);
}

function removeRow(row) {
    const i = rows.value.indexOf(row);
    if (i >= 0) {
        rows.value.splice(i, 1);
        syncTable();
    }
}
function clearAll() {
    rows.value = [];
    syncTable();
}

async function saveAll() {
    if (rows.value.length === 0) {
        toast.warning('Tidak ada data untuk disimpan.');
        return;
    }
    try {
        await api.post('/qc-lots/import', { data: rows.value }, { block: true });
        toast.success(`${rows.value.length} QC Lot diimport.`);
        rows.value = [];
        syncTable();
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal import QC Lot.');
    }
}

const tableRows = computed(() => table.rows.value);
</script>

<template>
    <AppLayout>
        <PageHeader :title="title">
            <template #actions>
                <Button variant="ghost" size="sm" @click="router.visit('/qc-lots')"><ArrowLeft /> Kembali</Button>
                <Button variant="outline" size="sm" @click="clearAll"><Trash2 /> Hapus Data</Button>
                <Button size="sm" @click="saveAll"><Save /> Simpan Data ({{ rows.length }})</Button>
            </template>
        </PageHeader>
        <div class="space-y-4">
            <div class="grid gap-4 lg:grid-cols-2">
                <Card class="p-4">
                    <FormField label="File Excel (.xlsx) / CSV">
                        <FileInput v-model="pickedFile" accept=".xlsx,.csv,.txt" accept-label="xlsx / csv / txt" @update:model-value="onFilePicked" />
                    </FormField>
                    <p class="mt-2 text-xs text-muted-foreground">
                        .xlsx monitoring: KODE ITEM (C), LOT (E), EXPIRED (F), Tanggal (M), Keterangan (N), PIC (O) — 3 baris header
                        dilewati, sheet pertama yang dibaca. File .xls lama Save As .xlsx dulu. CSV tetap: Product, Lot, Date, ED,
                        QC By, Note.
                    </p>
                </Card>
                <Card class="p-4">
                    <FormField label="Import dari teks (paste baris Excel monitoring, atau Product/Lot/Date/ED/QC By/Note dipisah Tab)">
                        <Textarea v-model="textBox" rows="4" placeholder="Paste dari spreadsheet..." />
                    </FormField>
                    <div class="mt-2 flex gap-2">
                        <Button variant="outline" size="sm" @click="importText"><Import /> Import Teks</Button>
                        <Button variant="ghost" size="sm" @click="textBox = ''">Bersihkan</Button>
                    </div>
                </Card>
            </div>
            <FormField label="Cari preview">
                <Input :model-value="searchBox" type="search" placeholder="Cari product / lot..." @input="onSearchInput" />
            </FormField>
            <DataTable
                :columns="columns"
                :rows="tableRows"
                :loading="false"
                :page="table.page.value"
                :total-pages="table.totalPages.value"
                :total="table.total.value"
                :per-page="table.perPage.value"
                empty-title="Belum ada data"
                empty-message="Import dari Excel atau teks di atas."
                @update:page="table.setPage"
                @update:per-page="table.setPerPage"
            >
                <template #actions="{ row }">
                    <Button variant="ghost" size="sm" @click="removeRow(row)"><Trash2 /></Button>
                </template>
            </DataTable>
        </div>
    </AppLayout>
</template>
