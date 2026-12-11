<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { ArrowLeft, Copy, Download, Eraser, FileDown, PackagePlus, Plus, Printer, RefreshCw, Save, Trash2 } from '@lucide/vue';
import PageHeader from '@/components/PageHeader.vue';
import DataTable from '@/components/DataTable.vue';
import FormField from '@/components/FormField.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Textarea from '@/components/ui/Textarea.vue';
import { useBlock } from '@/composables/useBlock';
import { useConfirm } from '@/composables/useConfirm';
import { useToast } from '@/composables/useToast';
import { useClientTable } from '@/composables/useClientTable';
import api from '@/lib/axios';
import web from '@/lib/web';

import KarganUnitSnModal from './KarganUnitSnModal.vue';

const props = defineProps({
    title: { type: String, default: 'Kargan Unit' },
    mode: { type: String, default: 'create' },
    record: { type: Object, default: null },
    products: { type: Array, default: () => [] },
    vendors: { type: Array, default: () => [] },
});

const toast = useToast();
const { confirm } = useConfirm();
const { withBlock } = useBlock();
const isEdit = computed(() => props.mode === 'edit');

const form = ref({
    vendor_id: props.record?.vendor_id ? String(props.record.vendor_id) : '',
    product_id: props.record?.product_id ? String(props.record.product_id) : '',
    masa: props.record?.masa ?? 1,
});
const errors = ref({});
let tmpSeq = 0;
const newRowKey = () => `tmp-${++tmpSeq}-${Date.now()}`;
const toRow = (i) => ({ id: i.id, sn: i.sn ?? '', _key: `id-${i.id}`, _original: i.sn ?? '', _saving: false, _error: '' });
const rows = ref((props.record?.items ?? []).map(toRow));
const importText = ref('');
const snModalOpen = ref(false);
const itemsSaving = ref(false);
const itemsRefreshing = ref(false);
// _key baris yang dicentang (DataTable selectable, lintas halaman).
const snSelected = ref([]);

// Tabel SN berpaging (client) — rows tetap sumber kebenaran.
// Input inline mengikat langsung ke objek row (referensi sama dengan
// isi tabel), jadi mengetik TIDAK perlu sync ulang (sync mereset ke hal. 1).
const snTable = useClientTable(null, { searchKeys: ['sn'], perPage: 20 });
const snSearchBox = ref('');
const snColumns = [{ key: 'sn', label: 'SN', mono: true }];
const snPerPageOptions = [20, 50, 100, 500];
function syncSnTable(preservePage = true) {
    const page = snTable.page.value;
    snTable.setRows(rows.value);
    snTable.setSearch(snSearchBox.value, 0);
    if (preservePage) {
        snTable.setPage(page);
    }
}
syncSnTable();

function onSnSearchInput(e) {
    snSearchBox.value = e.target.value;
    snTable.setSearch(e.target.value, 300);
}

const baseProductOptions = computed(() => props.products.map((p) => ({ label: `[${p.code}] ${p.name}`, value: String(p.id) })));
const vendorOptions = computed(() => props.vendors.map((v) => ({ label: v.name, value: String(v.id) })));
const knownProductOptions = ref(new Map(baseProductOptions.value.map((o) => [o.value, o])));
// Info product per id (code + odoo_id) untuk modal ambil SN.
const knownProductInfo = ref(new Map((props.products ?? []).map((p) => [String(p.id), { code: p.code ?? '', odooId: p.odoo_id ?? null }])));
if (props.record?.product) {
    knownProductInfo.value.set(String(props.record.product_id), {
        code: props.record.product.code ?? '',
        odooId: props.record.product.odoo_id ?? null,
    });
}
const productOptions = ref([...knownProductOptions.value.values()]);
const searchingProduct = ref(false);
const selectedProductInfo = computed(() => knownProductInfo.value.get(String(form.value.product_id)) ?? { code: '', odooId: null });

function withCurrentSelection(list) {
    const current = knownProductOptions.value.get(String(form.value.product_id));
    if (form.value.product_id && current && !list.some((o) => String(o.value) === String(current.value))) {
        return [current, ...list];
    }
    return list;
}

async function searchProduct(keyword) {
    const q = (keyword ?? '').trim();
    if (q.length < 1) {
        productOptions.value = withCurrentSelection(baseProductOptions.value);
        return;
    }
    searchingProduct.value = true;
    try {
        const res = await api.get('/products/search', { params: { q }, silent: true });
        const body = res.data?.data ?? [];
        const found = body.map((p) => ({ label: `[${p.code}] ${p.name}`, value: String(p.id) }));
        found.forEach((o) => knownProductOptions.value.set(String(o.value), o));
        body.forEach((p) => knownProductInfo.value.set(String(p.id), { code: p.code ?? '', odooId: p.odoo_id ?? null }));
        productOptions.value = withCurrentSelection(found);
    } catch (e) {
        productOptions.value = withCurrentSelection(baseProductOptions.value);
        toast.error(e.response?.data?.message ?? 'Gagal mencari product.');
    } finally {
        searchingProduct.value = false;
    }
}

function addRow() {
    rows.value.unshift({ sn: '', _key: newRowKey(), _original: '', _saving: false, _error: '', _isNew: true });
    syncSnTable(false);
}
function rowIndex(row) {
    const i = rows.value.findIndex((r) => r === row || (row?._key != null && r._key === row._key) || (row?.id != null && r.id === row.id));
    return i;
}
/** Simpan 1 baris SN langsung ke DB (dipicu blur / Enter di input tabel). */
async function saveRow(row) {
    if (!isEdit.value || !row || row._saving) {
        return;
    }
    const sn = String(row.sn ?? '').trim();
    if (!sn) {
        // Baris baru kosong: biarkan, jangan ganggu user yang masih mengetik.
        if (!row.id) {
            return;
        }
        row._error = 'SN wajib diisi.';
        return;
    }
    if (row.id && sn === row._original) {
        row._error = '';
        return;
    }
    row._saving = true;
    row._error = '';
    try {
        if (!row.id) {
            const res = await web.post(`/kargan-units/${props.record.id}/items`, { sns: [sn] }, { block: false, silent: true });
            const body = res.data?.data ?? {};
            const taken = body.taken ?? {};
            if ((body.added ?? 0) === 0) {
                row._error = taken[sn] ? `Sudah dipakai ${taken[sn]}.` : 'Sudah ada di unit ini.';
                toast.error(row._error);
                return;
            }
            const created = (body.items ?? []).find((it) => it.sn === sn);
            if (created) {
                row.id = created.id;
                row._key = `id-${created.id}`;
                delete row._isNew;
            }
            row.sn = sn;
            row._original = sn;
            syncSnTable();
        } else {
            await web.put(`/kargan-units/${props.record.id}/items/${row.id}`, { sn }, { block: false, silent: true });
            row.sn = sn;
            row._original = sn;
        }
    } catch (e) {
        if (e.response?.status === 422) {
            const msg = e.response.data?.errors?.sn?.[0] ?? 'SN duplikat.';
            row._error = msg;
            toast.error(msg);
        } else {
            row._error = e.response?.data?.message ?? 'Gagal menyimpan SN.';
            toast.error(row._error);
        }
    } finally {
        row._saving = false;
    }
}
async function removeRow(i) {
    const row = typeof i === 'number' ? rows.value[i] : i;
    const idx = typeof i === 'number' ? i : rowIndex(row);
    if (isEdit.value && row?.id) {
        try {
            await web.delete(`/kargan-units/${props.record.id}/items/${row.id}`, { block: true });
            if (idx >= 0) {
                rows.value.splice(idx, 1);
            }
            snSelected.value = snSelected.value.filter((k) => k !== row._key);
            syncSnTable();
            toast.success('SN dihapus.');
        } catch (e) {
            toast.error(e.response?.data?.message ?? 'Gagal menghapus SN.');
        }
        return;
    }
    if (idx >= 0) {
        rows.value.splice(idx, 1);
    }
    syncSnTable();
}

async function reloadItems() {
    if (!isEdit.value || itemsRefreshing.value) {
        return;
    }
    itemsRefreshing.value = true;
    try {
        const res = await web.get(`/kargan-units/${props.record.id}`, { silent: true });
        const d = res.data?.data ?? res.data;
        rows.value = (d?.items ?? []).map(toRow);
        // Buang centang yang sudah tidak ada (mis. habis hapus).
        snSelected.value = snSelected.value.filter((k) => rows.value.some((r) => r._key === k));
        syncSnTable();
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal memuat ulang SN.');
    } finally {
        itemsRefreshing.value = false;
    }
}

/** Simpan bulk SN langsung ke tabel (tidak menunggu Simpan), dipecah per 500 per request. */
const ITEMS_CHUNK = 500;
async function persistSns(sns, sourceLabel) {
    const fresh = [...new Set(sns.map((s) => String(s ?? '').trim()).filter(Boolean))];
    if (!fresh.length) {
        return 0;
    }
    itemsSaving.value = true;
    let added = 0;
    let skipped = 0;
    const taken = {};
    try {
        for (let i = 0; i < fresh.length; i += ITEMS_CHUNK) {
            const res = await web.post(`/kargan-units/${props.record.id}/items`, { sns: fresh.slice(i, i + ITEMS_CHUNK) }, { block: true });
            const body = res.data?.data ?? {};
            added += body.added ?? 0;
            skipped += body.skipped ?? 0;
            Object.assign(taken, body.taken ?? {});
        }
        await reloadItems();
        const takenList = Object.entries(taken).map(([sn, owner]) => `${sn} (${owner})`);
        let msg = `${added} SN ${sourceLabel} langsung tersimpan.`;
        const notes = [];
        if (skipped) {
            notes.push(`${skipped} sudah ada dilewati`);
        }
        if (takenList.length) {
            notes.push(`${takenList.length} dipakai unit lain dilewati: ${takenList.slice(0, 5).join(', ')}${takenList.length > 5 ? ', ...' : ''}`);
        }
        if (notes.length) {
            msg += ` (${notes.join('; ')})`;
        }
        toast.success(msg);
        return added;
    } catch (e) {
        if (e.response?.status === 422) {
            errors.value = e.response.data?.errors ?? {};
            toast.error('Ada SN duplikat, periksa kembali.');
        } else {
            toast.error(e.response?.data?.message ?? 'Gagal menyimpan SN.');
        }
        return 0;
    } finally {
        itemsSaving.value = false;
    }
}

function importRows() {
    const fresh = [];
    importText.value.split('\n').forEach((raw) => {
        const sn = raw.replace(/\r/g, '').trim();
        if (sn) {
            fresh.push(sn);
        }
    });
    importText.value = '';
    if (!fresh.length) {
        return;
    }
    // Langsung tersimpan ke tabel, bukan cuma di form.
    persistSns(fresh, 'dari import');
}

function onSnAdd(sns) {
    // Langsung tersimpan ke tabel (modal Stock/DO/RI).
    persistSns(sns, 'dari Stock/DO/RI');
}

function payloadSns() {
    return [...new Set(rows.value.map((r) => String(r.sn ?? '').trim()).filter(Boolean))];
}

/** Semua error validasi terkait SN (sns + sns.N) untuk ditampilkan di panel. */
const snsErrors = computed(() => Object.entries(errors.value ?? {})
    .filter(([key]) => key === 'sns' || key.startsWith('sns.'))
    .flatMap(([, messages]) => (Array.isArray(messages) ? messages : [messages])));

async function save() {
    errors.value = {};
    // Mode edit: SN sudah tersimpan per baris (inline), tombol Simpan
    // hanya menyimpan header agar tidak mengirim ribuan SN sekaligus.
    if (!form.value.product_id) {
        toast.error('Product wajib diisi.');
        return;
    }
    await withBlock(async () => {
        try {
            const payload = {
                product_id: Number(form.value.product_id),
                vendor_id: form.value.vendor_id ? Number(form.value.vendor_id) : null,
                masa: Number(form.value.masa) || 1,
            };
            if (isEdit.value) {
                await web.put(`/kargan-units/${props.record.id}`, payload, { block: true });
                toast.success('Header disimpan. SN sudah tersimpan otomatis per baris.');
            } else {
                const res = await web.post('/kargan-units', payload, { block: true });
                const id = res.data?.data?.id;
                toast.success('Kargan unit dibuat. Silakan masukkan SN.');
                router.visit(id ? `/kargan-units/${id}/edit` : '/kargan-units');
            }
        } catch (e) {
            if (e.response?.status === 422) {
                errors.value = e.response.data?.errors ?? {};
                toast.error('Periksa kembali isian form.');
            } else {
                toast.error(e.response?.data?.message ?? 'Gagal menyimpan kargan unit.');
            }
        }
    });
}

function goBack() {
    router.visit('/kargan-units');
}

/** Hapus SEMUA SN unit ini sekaligus (konfirmasi dulu). */
async function deleteAllItems() {
    if (!rows.value.length) {
        return;
    }
    const ok = await confirm({
        title: `Hapus ${rows.value.length} SN?`,
        message: 'Seluruh SN unit ini akan dihapus dan tidak bisa dikembalikan.',
        confirmText: 'Ya, hapus semua',
        tone: 'destructive',
    });
    if (!ok) {
        return;
    }
    try {
        const res = await web.delete(`/kargan-units/${props.record.id}/items`, { block: true });
        rows.value = [];
        snSelected.value = [];
        syncSnTable();
        toast.success(res.data?.message ?? 'Semua SN dihapus.');
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal menghapus SN.');
    }
}
function downloadCurrent() {
    if (isEdit.value) {
        window.open(`/kargan-units/${props.record.id}/download`, '_blank');
    }
}

/** ID item DB dari baris yang dicentang (baris baru yg belum tersimpan dilewati). */
const selectedItemIds = computed(() => snSelected.value
    .map((k) => rows.value.find((r) => r._key === k))
    .filter((r) => r?.id)
    .map((r) => r.id));

function downloadRow(row) {
    if (!row?.id) {
        toast.warning('Baris ini belum tersimpan, tidak bisa diunduh.');
        return;
    }
    window.open(`/kargan-units/${props.record.id}/download?items=${row.id}`, '_blank');
}

function printCurrent() {
    if (isEdit.value) {
        window.open(`/kargan-units/${props.record.id}/print`, '_blank');
    }
}

const duplicating = ref(false);
async function duplicateHeader() {
    if (!isEdit.value || duplicating.value) {
        return;
    }
    const ok = await confirm({ title: 'Duplikasi unit?', message: 'Header (vendor/product/masa) diduplikasi tanpa SN.', confirmText: 'Ya, duplikasi' });
    if (!ok) {
        return;
    }
    duplicating.value = true;
    await withBlock(async () => {
        try {
            const res = await web.post(`/kargan-units/${props.record.id}/duplicate`, {}, { block: true });
            const created = res.data?.data ?? res.data;
            toast.success(res.data?.message ?? 'Kargan unit diduplikasi (tanpa SN).');
            if (created?.id) {
                router.visit(`/kargan-units/${created.id}/edit`);
            }
        } catch (e) {
            toast.error(e.response?.data?.message ?? 'Gagal menduplikasi unit.');
        } finally {
            duplicating.value = false;
        }
    });
}

function printRow(row) {
    if (!row?.id) {
        toast.warning('Baris ini belum tersimpan, tidak bisa dicetak.');
        return;
    }
    window.open(`/kargan-units/${props.record.id}/print?items=${row.id}`, '_blank');
}

function printSelected() {
    if (!selectedItemIds.value.length) {
        toast.warning('Centang dulu SN yang mau dicetak.');
        return;
    }
    window.open(`/kargan-units/${props.record.id}/print?items=${selectedItemIds.value.join(',')}`, '_blank');
}

/** Unduh yang dicentang via POST body (URL GET kepanjangan kalau ratusan). */
const downloading = ref(false);
async function downloadSelected() {
    if (!selectedItemIds.value.length) {
        toast.warning('Centang dulu SN yang mau diunduh.');
        return;
    }
    if (downloading.value) {
        return;
    }
    downloading.value = true;
    try {
        const res = await web.post(`/kargan-units/${props.record.id}/download`, { items: selectedItemIds.value }, { responseType: 'blob', block: true });
        const blob = new Blob([res.data], { type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = fileNameFromDisposition(res.headers?.['content-disposition']) ?? `kargan-unit-${props.record.id}-${selectedItemIds.value.length}sn.docx`;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
        toast.success(`${selectedItemIds.value.length} SN diunduh.`);
    } catch (e) {
        // Error JSON ikut tertangani interceptor axios (res blob tidak bisa dibaca di sini).
    } finally {
        downloading.value = false;
    }
}

function fileNameFromDisposition(header) {
    if (!header) {
        return null;
    }
    const m = /filename[^;=\n]*=((['"]).*?\2|[^;\n]*)/.exec(String(header));
    const name = m?.[1]?.replace(/^"|"$/g, '').trim();
    return name || null;
}

function openSnModal() {
    if (!form.value.product_id) {
        toast.warning('Pilih product dulu sebelum ambil SN.');
        return;
    }
    snModalOpen.value = true;
}
</script>

<template>
    <div class="space-y-4">
        <PageHeader :title="title">
            <template #actions>
                <Button variant="outline" size="sm" @click="goBack"><ArrowLeft /> Kembali</Button>
                <Button v-if="isEdit" variant="outline" size="sm" @click="downloadCurrent"><Download /> Unduh Semua</Button>
                <Button v-if="isEdit" variant="outline" size="sm" @click="printCurrent"><Printer /> Print</Button>
                <Button v-if="isEdit" variant="outline" size="sm" :disabled="duplicating" @click="duplicateHeader"><Copy /> Duplikat</Button>
                <Button size="sm" @click="save"><Save /> Simpan</Button>
            </template>
        </PageHeader>
        <div class="grid gap-4" :class="isEdit ? 'lg:grid-cols-3' : 'mx-auto max-w-2xl'">
            <div class="space-y-4 rounded-lg border bg-white p-4" :class="{ 'lg:col-span-1': isEdit }">
                <FormField label="Vendor" :error="errors.vendor_id?.[0]">
                    <SearchableSelect v-model="form.vendor_id" :options="vendorOptions" placeholder="Pilih vendor..." />
                </FormField>
                <FormField label="Product" required :error="errors.product_id?.[0]">
                    <SearchableSelect :model-value="form.product_id" :options="productOptions" :loading="searchingProduct" placeholder="Pilih product... (ketik kode/nama)" @update:model-value="form.product_id = $event" @search="searchProduct" />
                </FormField>
                <FormField label="Masa (tahun)" required :error="errors.masa?.[0]">
                    <Input v-model="form.masa" type="number" min="1" max="20" />
                </FormField>
                <template v-if="isEdit">
                <FormField label="Import SN (1 baris = 1 SN)">
                    <Textarea v-model="importText" rows="5" placeholder="Tempel SN dari Excel..." />
                    <div class="mt-2 flex gap-2">
                        <Button variant="outline" size="sm" @click="importText = ''"><Eraser /> Clear</Button>
                        <Button variant="outline" size="sm" @click="importRows"><Plus /> Tambah</Button>
                    </div>
                </FormField>
                </template>
            </div>
            <div v-if="isEdit" class="lg:col-span-2">
                <div class="overflow-hidden rounded-lg border bg-white">
                    <div class="flex flex-wrap items-center gap-2 border-b px-3 py-2">
                        <Button size="sm" @click="addRow"><Plus /> SN</Button>
                        <Button variant="outline" size="sm" @click="openSnModal"><PackagePlus /> Ambil SN</Button>
                        <Button variant="outline" size="sm" :disabled="!selectedItemIds.length || downloading" @click="downloadSelected"><Download /> Unduh{{ selectedItemIds.length ? ` (${selectedItemIds.length})` : '' }}</Button>
                        <Button variant="outline" size="sm" :disabled="!selectedItemIds.length" @click="printSelected"><Printer /> Print{{ selectedItemIds.length ? ` (${selectedItemIds.length})` : '' }}</Button>
                        <Button variant="outline" size="sm" :disabled="itemsRefreshing" title="Muat ulang daftar SN dari database" @click="reloadItems"><RefreshCw :class="itemsRefreshing ? 'animate-spin' : ''" /> Refresh</Button>
                        <Button variant="destructive" size="sm" :disabled="!rows.length" @click="deleteAllItems"><Trash2 /> Hapus Semua</Button>
                        <Input :model-value="snSearchBox" type="search" placeholder="Cari SN..." class="max-w-xs" @input="onSnSearchInput" />
                        <span class="ml-auto text-xs text-slate-500">{{ payloadSns().length }} SN · tersimpan otomatis per baris</span>
                    </div>
                    <DataTable
                        :columns="snColumns"
                        :rows="snTable.rows.value"
                        :page="snTable.page.value"
                        :total-pages="snTable.totalPages.value"
                        :total="snTable.total.value"
                        :per-page="snTable.perPage.value"
                        :per-page-options="snPerPageOptions"
                        row-key="_key"
                        selectable
                        :selected="snSelected"
                        sortable
                        empty-title="Belum ada SN"
                        empty-message="Tambah manual, import, atau ambil dari Stock/DO/RI."
                        @update:page="snTable.setPage"
                        @update:per-page="snTable.setPerPage"
                        @update:selected="snSelected = $event"
                        @sort="snTable.toggleSort"
                    >
                        <template #cell-sn="{ row }">
                            <div class="min-w-0">
                                <Input
                                    v-model="row.sn"
                                    class="w-full font-mono"
                                    :class="row._error ? 'border-red-500' : ''"
                                    :disabled="row._saving"
                                    placeholder="SN... (Enter / klik luar untuk simpan)"
                                    @blur="saveRow(row)"
                                    @keydown.enter.prevent="$event.target.blur()"
                                />
                                <p v-if="row._saving" class="mt-1 text-[11px] text-slate-400">Menyimpan...</p>
                                <p v-else-if="row._error" class="mt-1 text-[11px] text-red-600">{{ row._error }}</p>
                            </div>
                        </template>
                        <template #actions="{ row }">
                            <div class="flex justify-end gap-1">
                                <Button variant="outline" size="sm" class="h-7 w-7 p-0" title="Cetak kartu SN ini" :disabled="!row.id" @click="printRow(row)"><Printer /></Button>
                                <Button variant="outline" size="sm" class="h-7 w-7 p-0" title="Unduh kartu SN ini" :disabled="!row.id" @click="downloadRow(row)"><FileDown /></Button>
                                <Button variant="outline" size="sm" class="h-7 w-7 p-0" title="Hapus" @click="removeRow(row)"><Trash2 /></Button>
                            </div>
                        </template>
                    </DataTable>
                    <div v-if="snsErrors.length" class="space-y-1 px-3 py-2">
                        <p v-for="(msg, i) in snsErrors" :key="i" class="text-xs text-red-600">{{ msg }}</p>
                    </div>
                </div>
            </div>
        </div>
        <KarganUnitSnModal v-model:open="snModalOpen" :product-code="selectedProductInfo.code" :odoo-id="selectedProductInfo.odooId" :existing="payloadSns()" @add="onSnAdd" />
    </div>
</template>
