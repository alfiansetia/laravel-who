<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { ArrowDown, ArrowLeft, ArrowRightLeft, ArrowUp, ChevronDown, Download, FilePlus, Printer, RefreshCw, Save, Search, Stamp, Trash2, X } from '@lucide/vue';
import PageHeader from '@/components/PageHeader.vue';
import AppModal from '@/components/AppModal.vue';
import FormField from '@/components/FormField.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Textarea from '@/components/ui/Textarea.vue';
import { useBlock } from '@/composables/useBlock';
import { useConfirm } from '@/composables/useConfirm';
import { useToast } from '@/composables/useToast';
import api from '@/lib/axios';
import web from '@/lib/web';
import { odooName } from '@/lib/odoo';
import { parseTujuan } from '@/lib/tujuan';

const props = defineProps({
    title: { type: String, default: 'BAST' },
    mode: { type: String, default: 'create' },
    bast: { type: Object, default: null },
    products: { type: Array, default: () => [] },
    nextNo: { type: [Number, String], default: '' },
});

const toast = useToast();
const { confirm } = useConfirm();
const { withBlock } = useBlock();
const isEdit = computed(() => props.mode === 'edit');

const form = ref({
    no: props.bast?.no ?? props.nextNo ?? '',
    do: props.bast?.do ?? '',
    name: props.bast?.name ?? '',
    address: props.bast?.address ?? '',
    city: props.bast?.city ?? '',
});
const errors = ref({});

// DO lookup Odoo (samakan Blade: input keyword + tombol GET DO + hasil dropdown)
const doKeyword = ref(props.bast?.do ?? 'CENT/OUT/');
const doOptions = ref([]);
const doLoading = ref(false);
const selectedDoId = ref('');

// Bill To (pemesan) kadang beda dari Ship To (penerima); BAST kadang harus
// atas nama Bill To, jadi tampilkan kartunya saat berbeda.
const billTo = ref(null);

function billAddressOf(detail) {
    if (!detail || !detail.id) {
        return '';
    }
    return [detail.street, detail.street2, detail.city, detail.zip]
        .filter((v) => v && v !== '-' && v !== false)
        .join(', ');
}

function useBillTo() {
    if (!billTo.value) {
        return;
    }
    form.value.name = parseTujuan(billTo.value.name) || form.value.name;
    if (billTo.value.address) {
        form.value.address = billTo.value.address;
    }
    if (billTo.value.city) {
        form.value.city = billTo.value.city;
    }
    toast.success('Kepada diisi dari Bill To.');
}

function doLabel(d) {
    let name = d.name ?? d.do ?? d.id;
    if (d.group_id) {
        name += ` (${Array.isArray(d.group_id) ? d.group_id[1] : d.group_id})`;
    }
    if (d.partner_id) {
        name += ` ${Array.isArray(d.partner_id) ? d.partner_id[1] : d.partner_id}`;
    }
    return name;
}

async function searchDo(keyword, overlay = false) {
    doKeyword.value = keyword ?? doKeyword.value;
    if (!doKeyword.value || doKeyword.value.length < 1) {
        return;
    }
    doLoading.value = true;
    const run = async () => {
        try {
            const res = await api.get('/do', { params: { search: doKeyword.value }, silent: true, ...(overlay ? { block: true } : {}) });
            const body = res.data?.data ?? res.data ?? [];
            const list = Array.isArray(body) ? body : (body.data ?? []);
            doOptions.value = list.map((d) => ({ label: doLabel(d), value: String(d.id), raw: d }));
        } catch (e) {
            doOptions.value = [];
            toast.error(e.response?.data?.message ?? 'Gagal memuat DO.');
        } finally {
            doLoading.value = false;
        }
    };
    if (overlay) {
        await withBlock(run);
    } else {
        await run();
    }
}

async function pickDo(val) {
    selectedDoId.value = val;
    billTo.value = null;
    if (!val) {
        return;
    }
    await withBlock(async () => {
        try {
            const res = await api.get(`/do/${val}`, { block: true, silent: true });
            const d = res.data?.data ?? res.data;
            form.value.do = d.name ?? form.value.do;
            form.value.name = parseTujuan(odooName(d.partner_id)) || form.value.name;
            const addr = [d.partner_address, d.partner_address2, d.partner_address3, d.partner_address4].filter(Boolean).join(', ');
            if (addr) {
                form.value.address = addr;
            }
            const city = d.partner_address3 ?? '';
            if (city) {
                form.value.city = city;
            }
            const shipName = odooName(d.partner_id);
            const billName = d.bill_to_detail?.name || (d.bill_to ? odooName(d.bill_to) : '');
            if (billName && billName !== '-' && billName !== shipName) {
                billTo.value = {
                    name: billName,
                    address: billAddressOf(d.bill_to_detail),
                    city: d.bill_to_detail?.city && d.bill_to_detail.city !== '-' ? d.bill_to_detail.city : '',
                    phone: [d.bill_to_detail?.phone, d.bill_to_detail?.mobile]
                        .filter((v) => v && v !== '-' && v !== false)
                        .join(' / '),
                };
            }
            toast.success('Data DO dimuat.');
        } catch (e) {
            toast.error(e.response?.data?.message ?? 'Gagal memuat DO.');
        }
    });
}

async function saveHeader() {
    errors.value = {};
    if (!form.value.do.trim() || !form.value.name.trim() || !form.value.address.trim() || !form.value.city.trim()) {
        toast.error('DO, nama, alamat, dan kota wajib diisi.');
        return;
    }
    await withBlock(async () => {
        try {
            if (isEdit.value) {
                await web.put(`/basts/${props.bast.id}`, form.value, { block: true });
                toast.success('BAST disimpan.');
            } else {
                const res = await web.post('/basts', form.value, { block: true });
                const created = res.data?.data ?? res.data;
                toast.success('BAST dibuat.');
                if (created?.id) {
                    window.open(`/basts/${created.id}/edit`, '_blank');
                }
            }
        } catch (e) {
            if (e.response?.status === 422) {
                errors.value = e.response.data?.errors ?? {};
            }
        }
    });
}

function goBack() {
    router.visit('/basts');
}

function closeTab() {
    window.close();
}

// Items (edit only)
const items = ref([]);
const itemsLoading = ref(false);
const itemModalOpen = ref(false);
const itemEditing = ref(null);
const itemForm = ref({ product: '', qty: '100', satuan: 'EA', lot: '', is_kelengkapan: false });
const itemErrors = ref({});

const satuanOptions = ['Pcs', 'Pck', 'Unit', 'EA', 'Box', 'Btl', 'Vial'].map((s) => ({ label: s, value: s }));
const productOptions = computed(() =>
    props.products.map((p) => ({ label: `[${p.code}] ${p.name}`, value: String(p.id) })),
);

async function loadItems() {
    if (!isEdit.value) {
        return;
    }
    itemsLoading.value = true;
    try {
        const res = await web.get('/detail-basts', { params: { bast_id: props.bast.id }, silent: true });
        const body = res.data?.data ?? res.data ?? [];
        items.value = Array.isArray(body) ? body : (body.data ?? []);
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal memuat item.');
    } finally {
        itemsLoading.value = false;
    }
}

function openAddItem() {
    itemEditing.value = null;
    itemForm.value = { product: '', qty: '100', satuan: 'EA', lot: '', is_kelengkapan: false };
    itemErrors.value = {};
    itemModalOpen.value = true;
}
function openEditItem(row) {
    itemEditing.value = row;
    itemForm.value = { product: String(row.product_id ?? row.product?.id ?? ''), qty: String(row.qty ?? ''), satuan: row.satuan ?? 'EA', lot: row.lot ?? '', is_kelengkapan: Boolean(row.is_kelengkapan) };
    itemErrors.value = {};
    itemModalOpen.value = true;
}

async function saveItem() {
    itemErrors.value = {};
    await withBlock(async () => {
        try {
            if (itemEditing.value) {
                await web.put(`/detail-basts/${itemEditing.value.id}`, { qty: itemForm.value.qty, satuan: itemForm.value.satuan, lot: itemForm.value.lot, is_kelengkapan: itemForm.value.is_kelengkapan }, { block: true });
            } else {
                await web.post('/detail-basts', { bast: props.bast.id, product: Number(itemForm.value.product), qty: itemForm.value.qty, satuan: itemForm.value.satuan, lot: itemForm.value.lot, is_kelengkapan: itemForm.value.is_kelengkapan }, { block: true });
            }
            toast.success('Item disimpan.');
            itemModalOpen.value = false;
            loadItems();
        } catch (e) {
            if (e.response?.status === 422) {
                itemErrors.value = e.response.data?.errors ?? {};
            }
        }
    });
}

async function deleteItem(row) {
    const ok = await confirm({ title: 'Hapus item?', message: `${row.product?.code ?? ''}`, confirmText: 'Ya, hapus', tone: 'destructive' });
    if (!ok) {
        return;
    }
    await withBlock(async () => {
        try {
            await web.delete(`/detail-basts/${row.id}`, { block: true });
            toast.success('Item dihapus.');
            loadItems();
        } catch (e) {
            toast.error(e.response?.data?.message ?? 'Gagal menghapus item.');
        }
    });
}

async function orderItem(row, type) {
    await withBlock(async () => {
        try {
            await web.post(`/detail-basts/${row.id}/order`, { type }, { block: true });
            loadItems();
        } catch (e) {
            toast.error(e.response?.data?.message ?? 'Gagal mengurutkan item.');
        }
    });
}

async function karganItem(row) {
    const ok = await confirm({ title: 'Buat kargan?', message: `Dari item ${row.product?.code ?? ''}`, confirmText: 'Ya, lanjutkan' });
    if (!ok) {
        return;
    }
    await withBlock(async () => {
        try {
            const res = await web.post(`/detail-basts/${row.id}/kargan`, {}, { block: true });
            const k = res.data?.data ?? res.data;
            toast.success('Kargan dibuat.');
            if (k?.id) {
                window.open(`/kargans/${k.id}/edit`, '_blank');
            }
        } catch (e) {
            toast.error(e.response?.data?.message ?? 'Gagal membuat kargan.');
        }
    });
}

async function syncOdoo() {
    await withBlock(async () => {
        try {
            const res = await web.get(`/basts/${props.bast.id}/sync`, { block: true });
            toast.success(res.data?.data?.message ?? res.data?.message ?? 'Sinkron selesai.');
            loadItems();
        } catch (e) {
            toast.error(e.response?.data?.message ?? 'Gagal menyinkron Odoo.');
        }
    });
}

function downloadFile(type = 'tanda_terima') {
    window.open(`/basts/${props.bast.id}/download?type=${type}`, '_blank');
}
function downloadZip() {
    window.open(`/basts/${props.bast.id}/download-zip`, '_blank');
}
function downloadCombined() {
    window.open(`/basts/${props.bast.id}/download-combined`, '_blank');
}
function printBast(type = 'tanda_terima') {
    window.open(`/basts/${props.bast.id}/print?type=${type}`, '_blank');
}

const docMenuOpen = ref(false);

if (isEdit.value) {
    loadItems();
}
</script>

<template>
    <div class="space-y-4">
        <PageHeader :title="title">
            <template #actions>
                <Button variant="outline" size="sm" @click="goBack"><ArrowLeft /> Kembali</Button>
                <Button v-if="isEdit" variant="outline" size="sm" @click="closeTab"><X /> Tutup</Button>
                <Button v-if="!isEdit" size="sm" @click="saveHeader"><Save /> Simpan & Lanjut ke Item</Button>
            </template>
        </PageHeader>

        <div class="rounded-lg border bg-white p-4">
            <div class="grid gap-4 sm:grid-cols-2">
                <FormField label="Cari No DO">
                    <div class="flex gap-2">
                        <Input v-model="doKeyword" placeholder="CENT/OUT/" class="flex-1" @keyup.enter="searchDo(null, true)" />
                        <Button variant="outline" size="sm" @click="searchDo(null, true)"><Search /> GET DO</Button>
                    </div>
                </FormField>
                <FormField label="Pilih Hasil Pencarian">
                    <SearchableSelect :model-value="selectedDoId" :options="doOptions" :loading="doLoading" placeholder="--- Pilih Hasil Pencarian ---" @update:model-value="pickDo" @search="searchDo" />
                </FormField>
                <div v-if="billTo" class="rounded-lg border border-amber-200 bg-amber-50 p-3 sm:col-span-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <b class="text-sm">Bill To (pemesan) beda dari Ship To</b>
                        <Button variant="outline" size="sm" class="ml-auto bg-white" @click="useBillTo"><ArrowRightLeft /> Pakai sebagai Kepada</Button>
                    </div>
                    <p class="mt-1 text-sm font-semibold">{{ billTo.name }}</p>
                    <p v-if="billTo.address" class="text-sm text-slate-600">{{ billTo.address }}</p>
                    <p v-if="billTo.phone" class="text-sm text-slate-600">{{ billTo.phone }}</p>
                </div>
                <FormField label="Kepada" required :error="errors.name?.[0]">
                    <Textarea v-model="form.name" rows="4" placeholder="Nama Penerima" />
                </FormField>
                <FormField label="Alamat Lengkap" required :error="errors.address?.[0]">
                    <Textarea v-model="form.address" rows="4" placeholder="Alamat Pengiriman" />
                </FormField>
                <FormField label="Kota" required :error="errors.city?.[0]">
                    <Input v-model="form.city" placeholder="Kota..." />
                </FormField>
                <FormField label="No Surat Jalan / DO" required :error="errors.do?.[0]">
                    <Input v-model="form.do" placeholder="Nomor DO" class="font-bold" />
                </FormField>
                <FormField label="No" :error="errors.no?.[0]">
                    <Input v-model="form.no" type="number" min="1" placeholder="No urut BAST..." />
                </FormField>
            </div>
        </div>

        <div v-if="isEdit" class="rounded-lg border bg-white">
            <div class="flex flex-wrap items-center gap-2 border-b px-3 py-2">
                <b class="text-sm">Item BAST ({{ items.length }})</b>
                <span class="ml-auto flex flex-wrap items-center gap-1">
                    <Button size="sm" @click="openAddItem"><FilePlus /> Tambah Item</Button>
                    <span class="relative">
                        <Button variant="outline" size="sm" @click="docMenuOpen = !docMenuOpen"><Printer /> Print / Unduh <ChevronDown /></Button>
                        <span v-if="docMenuOpen" class="fixed inset-0 z-40" @click="docMenuOpen = false" />
                        <span v-if="docMenuOpen" class="absolute right-0 z-50 mt-1 w-56 rounded-lg border bg-white p-1 text-left shadow-lg">
                            <p class="px-2 py-1 text-[11px] font-semibold uppercase tracking-wide text-slate-400">Print</p>
                            <button type="button" class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-sm hover:bg-accent" @click="docMenuOpen = false; printBast('tanda_terima')"><Printer class="size-4 text-slate-500" /> Tanda Terima</button>
                            <button type="button" class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-sm hover:bg-accent" @click="docMenuOpen = false; printBast('training')"><Printer class="size-4 text-slate-500" /> Training</button>
                            <button type="button" class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-sm hover:bg-accent" @click="docMenuOpen = false; printBast('bast')"><Printer class="size-4 text-slate-500" /> BAST</button>
                            <p class="mt-1 border-t px-2 pb-1 pt-2 text-[11px] font-semibold uppercase tracking-wide text-slate-400">Docx</p>
                            <button type="button" class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-sm hover:bg-accent" @click="docMenuOpen = false; downloadFile('tanda_terima')"><Download class="size-4 text-slate-500" /> Docx Terima</button>
                            <button type="button" class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-sm hover:bg-accent" @click="docMenuOpen = false; downloadFile('training')"><Download class="size-4 text-slate-500" /> Docx Training</button>
                            <button type="button" class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-sm hover:bg-accent" @click="docMenuOpen = false; downloadFile('bast')"><Download class="size-4 text-slate-500" /> Docx BAST</button>
                            <button type="button" class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-sm hover:bg-accent" @click="docMenuOpen = false; downloadCombined()"><Download class="size-4 text-slate-500" /> Docx Gabungan (3 dokumen)</button>
                        </span>
                    </span>
                    <Button variant="outline" size="sm" @click="downloadZip"><Download /> ZIP</Button>
                    <Button variant="outline" size="sm" @click="syncOdoo"><RefreshCw /> Sync Odoo</Button>
                    <Button size="sm" @click="saveHeader"><Save /> Simpan</Button>
                </span>
            </div>
            <div v-if="itemsLoading" class="space-y-2 p-3">
                <div v-for="n in 4" :key="n" class="h-4 animate-pulse rounded bg-slate-100" />
            </div>
            <div v-else-if="items.length === 0" class="p-6 text-center text-sm text-slate-500">Belum ada item. Tambah atau Sync Odoo.</div>
            <div v-else class="divide-y">
                <div v-for="(row, i) in items" :key="row.id" class="flex flex-wrap items-center gap-2 px-3 py-2 text-sm">
                    <span class="w-8 text-xs text-slate-500">{{ i + 1 }}</span>
                    <span class="min-w-40 flex-1"><b>[{{ row.product?.code ?? '-' }}]</b> {{ row.product?.name ?? '-' }} <span v-if="row.is_kelengkapan" class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-[11px] font-semibold text-amber-700">Kelengkapan</span></span>
                    <span class="font-mono">{{ row.qty ?? '-' }} {{ row.satuan ?? '' }}</span>
                    <span class="font-mono text-xs text-slate-500">{{ row.lot ?? '-' }}</span>
                    <span class="flex gap-1">
                        <Button variant="outline" size="sm" title="Naik" :disabled="i === 0" @click="orderItem(row, 'up')"><ArrowUp /></Button>
                        <Button variant="outline" size="sm" title="Turun" :disabled="i === items.length - 1" @click="orderItem(row, 'down')"><ArrowDown /></Button>
                        <Button variant="outline" size="sm" title="Buat kargan" @click="karganItem(row)"><Stamp /></Button>
                        <Button variant="outline" size="sm" @click="openEditItem(row)">Edit</Button>
                        <Button variant="outline" size="sm" title="Hapus" @click="deleteItem(row)"><Trash2 /></Button>
                    </span>
                </div>
            </div>
        </div>

        <AppModal v-model:open="itemModalOpen" :title="itemEditing ? 'Edit Item' : 'Tambah Item'" size="md">
            <div class="space-y-3">
                <FormField v-if="!itemEditing" label="Product" required>
                    <SearchableSelect v-model="itemForm.product" :options="productOptions" placeholder="Pilih product..." />
                </FormField>
                <div class="grid grid-cols-2 gap-3">
                    <FormField label="Qty" required>
                        <Input v-model="itemForm.qty" placeholder="100" />
                    </FormField>
                    <FormField label="Satuan" required>
                        <SearchableSelect v-model="itemForm.satuan" :options="satuanOptions" placeholder="EA" />
                    </FormField>
                </div>
                <FormField label="Lot / Expiration Date (ED)">
                    <Textarea v-model="itemForm.lot" rows="5" placeholder="Masukkan keterangan Lot atau ED..." />
                </FormField>
                <label class="flex items-center gap-2 text-sm"><input v-model="itemForm.is_kelengkapan" type="checkbox" class="size-4 accent-primary" /> Kelengkapan</label>
            </div>
            <template #footer>
                <Button variant="ghost" @click="itemModalOpen = false">Batal</Button>
                <Button @click="saveItem"><Save /> Simpan</Button>
            </template>
        </AppModal>
    </div>
</template>
