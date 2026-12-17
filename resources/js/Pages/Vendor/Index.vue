<script setup>
import { computed, ref } from 'vue';
import { Copy, Pencil, Plus, RefreshCw, Save, Trash2 } from '@lucide/vue';
import AppLayout from '@/components/AppLayout.vue';
import PageHeader from '@/components/PageHeader.vue';
import DataTable from '@/components/DataTable.vue';
import AppModal from '@/components/AppModal.vue';
import TableToolbar from '@/components/TableToolbar.vue';
import FormField from '@/components/FormField.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import { useTableQuery } from '@/composables/useTableQuery';
import { useConfirm } from '@/composables/useConfirm';
import { useToast } from '@/composables/useToast';
import api from '@/lib/web';
import { copyRows } from '@/lib/export';

const props = defineProps({
    title: { type: String, default: 'Vendor' },
    filters: { type: Object, default: () => ({}) },
});

const toast = useToast();
const { confirm } = useConfirm();
const query = useTableQuery((p) => api.get('/vendors', { params: p }), {
    search: props.filters.search ?? '',
    page: Number(props.filters.page ?? 1),
});
const selected = ref([]);

const searchBox = ref(props.filters.search ?? '');

function resetFilter() {
    searchBox.value = '';
    query.setSearch('', 0);
}

const columns = [
    { key: 'name', label: 'Nama Vendor', wrap: true },
    { key: 'desc', label: 'Deskripsi', wrap: true },
    { key: 'packs_count', label: 'Pack', align: 'center', mono: true },
];
const perPageOptions = [10, 25, 50, 100, 200];

const exportRows = computed(() =>
    query.rows.value.map((r) => ({ name: r.name ?? '', desc: r.desc ?? '', packs_count: r.packs_count ?? 0 })),
);

// Add / Edit
const formOpen = ref(false);
const isEdit = ref(false);
const editId = ref(null);
const form = ref({ name: '', desc: '' });
const errors = ref({});

function openAdd() {
    isEdit.value = false;
    editId.value = null;
    form.value = { name: '', desc: '' };
    errors.value = {};
    formOpen.value = true;
}
async function openEdit(row) {
    isEdit.value = true;
    editId.value = row.id;
    errors.value = {};
    try {
        const res = await api.get(`/vendors/${row.id}`, { silent: true, block: true });
        const d = res.data?.data ?? res.data;
        form.value = { name: d.name ?? '', desc: d.desc ?? '' };
    } catch (e) {
        form.value = { name: row.name ?? '', desc: row.desc ?? '' };
        toast.error(e.response?.data?.message ?? 'Gagal memuat detail vendor.');
    }
    formOpen.value = true;
}
async function saveForm() {
    errors.value = {};
    try {
        if (isEdit.value) {
            await api.put(`/vendors/${editId.value}`, { ...form.value }, { block: true });
            toast.success('Vendor diperbarui.');
        } else {
            await api.post('/vendors', { ...form.value }, { block: true });
            toast.success('Vendor ditambah.');
        }
        formOpen.value = false;
        query.fetch();
    } catch (e) {
        if (e.response?.status === 422) {
            errors.value = e.response.data?.errors ?? {};
        }
        toast.error(e.response?.data?.message ?? 'Gagal menyimpan vendor.');
    }
}
async function deleteRow(row) {
    const ok = await confirm({ title: 'Hapus vendor?', message: row.name ?? '', confirmText: 'Ya, hapus', tone: 'destructive' });
    if (!ok) {
        return;
    }
    try {
        await api.delete(`/vendors/${row.id}`, { block: true });
        toast.success('Vendor dihapus.');
        query.fetch();
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal menghapus vendor.');
    }
}
async function deleteBatch() {
    if (selected.value.length === 0) {
        toast.warning('Pilih minimal 1 vendor untuk dihapus.');
        return;
    }
    const ok = await confirm({ title: `Hapus ${selected.value.length} vendor?`, message: 'Data yang dihapus tidak dapat dikembalikan.', confirmText: 'Ya, hapus', tone: 'destructive' });
    if (!ok) {
        return;
    }
    try {
        await api.delete('/vendors', { data: { ids: selected.value }, block: true });
        toast.success('Vendor dihapus.');
        selected.value = [];
        query.fetch();
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal menghapus vendor.');
    }
}

query.fetch();
</script>

<template>
    <AppLayout>
        <PageHeader :title="title">
            <template #actions>
                <Button variant="outline" size="sm" @click="copyRows(exportRows, ['name', 'desc', 'packs_count'], 'vendor')"><Copy /> Salin</Button>
                <Button variant="destructive" size="sm" :disabled="selected.length === 0" @click="deleteBatch"><Trash2 /> Hapus Terpilih{{ selected.length ? ` (${selected.length})` : '' }}</Button>
                <Button size="sm" @click="openAdd"><Plus /> Add</Button>
            </template>
        </PageHeader>
        <div class="space-y-4">
            <TableToolbar v-model="searchBox" placeholder="Cari nama / deskripsi vendor..." @search="query.setSearch" @reset="resetFilter">
                <Button variant="outline" size="sm" @click="query.fetch()"><RefreshCw /> Segarkan</Button>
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
                :selected="selected"
                selectable
                clickable
                empty-title="Vendor tidak ditemukan"
                empty-message="Ubah kata kunci pencarian atau tambah vendor baru."
                @update:page="query.setPage"
                @update:per-page="query.setPerPage"
                @update:selected="selected = $event"
                @row-click="openEdit"
            >
                <template #cell-name="{ row }"><b>{{ row.name }}</b></template>
                <template #cell-desc="{ row }">{{ row.desc || '-' }}</template>
                <template #cell-packs_count="{ row }">{{ row.packs_count ?? 0 }}</template>
                <template #actions="{ row }">
                    <div class="flex justify-end gap-1">
                        <Button variant="ghost" size="sm" title="Edit" @click="openEdit(row)"><Pencil /></Button>
                        <Button variant="ghost" size="sm" title="Hapus" @click="deleteRow(row)"><Trash2 /></Button>
                    </div>
                </template>
            </DataTable>
        </div>

        <AppModal v-model:open="formOpen" :title="isEdit ? 'Edit Vendor' : 'Tambah Vendor'" size="md">
            <div class="grid gap-3">
                <FormField label="Nama Vendor" required :error="errors.name?.[0]">
                    <Input v-model="form.name" placeholder="Nama vendor..." />
                </FormField>
                <FormField label="Deskripsi" :error="errors.desc?.[0]">
                    <Input v-model="form.desc" placeholder="Keterangan (opsional)..." />
                </FormField>
            </div>
            <template #footer>
                <Button variant="ghost" @click="formOpen = false">Batal</Button>
                <Button @click="saveForm"><Save /> Simpan</Button>
            </template>
        </AppModal>
    </AppLayout>
</template>
