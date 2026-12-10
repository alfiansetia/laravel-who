<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { Copy, Download, Plus, Printer, RefreshCw, Trash2 } from '@lucide/vue';
import AppLayout from '@/components/AppLayout.vue';
import PageHeader from '@/components/PageHeader.vue';
import DataTable from '@/components/DataTable.vue';
import FormField from '@/components/FormField.vue';
import TableToolbar from '@/components/TableToolbar.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import { useTableQuery } from '@/composables/useTableQuery';
import { useBlock } from '@/composables/useBlock';
import { useConfirm } from '@/composables/useConfirm';
import { useToast } from '@/composables/useToast';
import api from '@/lib/web';
import { copyRows } from '@/lib/export';

const props = defineProps({
    title: { type: String, default: 'Kargan Unit' },
    filters: { type: Object, default: () => ({}) },
});

const toast = useToast();
const { confirm } = useConfirm();
const { withBlock } = useBlock();
const query = useTableQuery((p) => api.get('/kargan-units', { params: p }), {
    search: props.filters.search ?? '',
    page: Number(props.filters.page ?? 1),
    filters: {
        product: props.filters.product ?? '',
        sn: props.filters.sn ?? '',
    },
});

const searchBox = ref(props.filters.search ?? '');
const productBox = ref(props.filters.product ?? '');
const snBox = ref(props.filters.sn ?? '');
const selected = ref([]);

const activeCount = computed(() => [productBox.value.trim(), snBox.value.trim()].filter(Boolean).length);

function onProductInput(e) {
    const raw = e.target.value ?? '';
    productBox.value = raw;
    query.setFilters({ product: String(raw).trim() }, 1000);
}

function onSnInput(e) {
    const raw = e.target.value ?? '';
    snBox.value = raw;
    query.setFilters({ sn: String(raw).trim() }, 1000);
}

function resetFilter() {
    searchBox.value = '';
    productBox.value = '';
    snBox.value = '';
    selected.value = [];
    query.setSearch('', 0);
    query.setFilters({ product: '', sn: '' });
}
const columns = [
    { key: 'product', label: 'Product' },
    { key: 'vendor', label: 'Vendor' },
    { key: 'masa', label: 'Masa', align: 'center' },
    { key: 'sn_count', label: 'Total SN', align: 'center' },
];
const perPageOptions = [10, 25, 50, 100, 200];

const exportRows = computed(() =>
    query.rows.value.map((r) => ({
        product: r.product ? `[${r.product.code}] ${r.product.name}` : '-',
        vendor: r.vendor?.name ?? '-',
        masa: `${r.masa ?? 1} Tahun`,
        sn: r.items_count ?? 0,
    })),
);

function goCreate() {
    router.visit('/kargan-units/create');
}
function goEdit(row) {
    router.visit(`/kargan-units/${row.id}/edit`);
}
function downloadRow(row) {
    window.open(`/kargan-units/${row.id}/download`, '_blank');
}
function printRow(row) {
    window.open(`/kargan-units/${row.id}/print`, '_blank');
}

async function deleteBatch() {
    if (selected.value.length === 0) {
        toast.warning('Pilih data yang akan dihapus.');
        return;
    }
    const ok = await confirm({ title: `Hapus ${selected.value.length} unit?`, message: 'Data yang dihapus tidak bisa dikembalikan.', confirmText: 'Ya, hapus', tone: 'destructive' });
    if (!ok) {
        return;
    }
    await withBlock(async () => {
        try {
            await api.delete('/kargan-units', { data: { ids: selected.value.map(Number) }, block: true });
            toast.success('Kargan unit dihapus.');
            selected.value = [];
            query.fetch();
        } catch (e) {
            toast.error(e.response?.data?.message ?? 'Gagal menghapus kargan unit.');
        }
    });
}

query.fetch();
</script>

<template>
    <AppLayout>
        <PageHeader :title="title">
            <template #actions>
                <Button variant="outline" size="sm" @click="copyRows(exportRows, ['product', 'vendor', 'masa', 'sn'], 'kargan unit')"><Copy /> Salin</Button>
                <Button variant="destructive" size="sm" :disabled="selected.length === 0" @click="deleteBatch"><Trash2 /> Hapus{{ selected.length ? ` (${selected.length})` : '' }}</Button>
                <Button size="sm" @click="goCreate"><Plus /> Tambah Unit</Button>
            </template>
        </PageHeader>
        <div class="space-y-4">
            <TableToolbar v-model="searchBox" placeholder="Cari product, vendor, SN..." :active-count="activeCount" @search="query.setSearch" @reset="resetFilter">
                <Button variant="outline" size="sm" @click="query.fetch()"><RefreshCw /> Segarkan</Button>
                <template #filters>
                    <FormField label="Product">
                        <Input :model-value="productBox" placeholder="Cari kode / nama product..." @input="onProductInput" />
                    </FormField>
                    <FormField label="SN">
                        <Input :model-value="snBox" placeholder="Cari SN..." @input="onSnInput" />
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
                :selected="selected"
                selectable
                clickable
                empty-title="Kargan unit tidak ditemukan"
                empty-message="Ubah kata kunci pencarian."
                @update:page="query.setPage"
                @update:per-page="query.setPerPage"
                @update:selected="selected = $event"
                @row-click="goEdit"
            >
                <template #cell-product="{ row }">
                    <span class="block max-w-[320px] truncate" :title="row.product ? `[${row.product.code}] ${row.product.name}` : '-'">{{ row.product ? `[${row.product.code}] ${row.product.name}` : '-' }}</span>
                </template>
                <template #cell-vendor="{ row }">{{ row.vendor?.name ?? '-' }}</template>
                <template #cell-masa="{ row }">{{ row.masa ?? 1 }} Tahun</template>
                <template #cell-sn_count="{ row }">{{ row.items_count ?? 0 }}</template>
                <template #actions="{ row }">
                    <div class="flex justify-end gap-1">
                        <Button variant="outline" size="sm" title="Unduh DOCX (1 SN = 1 halaman A6)" @click="downloadRow(row)"><Download /></Button>
                        <Button variant="outline" size="sm" title="Cetak HTML (1 SN = 1 halaman A6)" @click="printRow(row)"><Printer /></Button>
                    </div>
                </template>
            </DataTable>
        </div>
    </AppLayout>
</template>
