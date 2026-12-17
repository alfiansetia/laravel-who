<script setup>
import { computed, ref } from 'vue';
import { Check, Copy, RefreshCw, Share } from '@lucide/vue';
import AppLayout from '@/components/AppLayout.vue';
import PageHeader from '@/components/PageHeader.vue';
import DataTable from '@/components/DataTable.vue';
import AppModal from '@/components/AppModal.vue';
import TableToolbar from '@/components/TableToolbar.vue';
import Button from '@/components/ui/Button.vue';
import { useTableQuery } from '@/composables/useTableQuery';
import { useConfirm } from '@/composables/useConfirm';
import { useToast } from '@/composables/useToast';
import api from '@/lib/axios';
import web from '@/lib/web';
import { copyRows, copyText } from '@/lib/export';
import { odooName } from '@/lib/odoo';

const props = defineProps({
    title: { type: String, default: 'Supplier' },
    filters: { type: Object, default: () => ({}) },
});

const toast = useToast();
const { confirm } = useConfirm();
const query = useTableQuery((p) => api.get('/vendor-odoo', { params: p }), {
    search: props.filters.search ?? '',
    page: Number(props.filters.page ?? 1),
});
const detailOpen = ref(false);
const detail = ref(null);
const detailLoading = ref(false);
const activeRow = ref(null);

const searchBox = ref(props.filters.search ?? '');

function vendorName(row) {
    return row.display_name ?? row.name ?? '-';
}

const columns = [
    { key: 'name', label: 'Supplier' },
    { key: 'phone', label: 'Telepon' },
    { key: 'email', label: 'Email' },
    { key: 'city', label: 'Kota' },
];

const perPageOptions = [10, 25, 50, 100, 500, 1000];

const mainExportRows = computed(() => query.rows.value.map((row) => ({
    name: vendorName(row),
    phone: row.phone ?? '',
    email: row.email ?? '',
    city: row.city ?? '',
})));

const contactText = computed(() => {
    const d = detail.value ?? activeRow.value;
    if (!d) {
        return '';
    }
    const address = [d.street, d.street2, d.city, d.zip].filter(Boolean).join(', ');
    return [vendorName(d), d.phone ?? '', d.email ?? '', address].filter(Boolean).join('\n');
});

async function openDetail(row) {
    activeRow.value = row;
    detailOpen.value = true;
    detailLoading.value = true;
    try {
        const res = await api.get(`/vendor-odoo/${row.id}`, { silent: true, block: true });
        detail.value = res.data?.data ?? res.data;
    } catch (e) {
        detail.value = row;
        toast.error(e.response?.data?.message ?? 'Gagal memuat detail supplier.');
    } finally {
        detailLoading.value = false;
    }
}

// Salin supplier Odoo ini ke tabel vendors lokal (nama unik ditegakkan backend).
async function sendToVendor(row) {
    const name = vendorName(row);
    const ok = await confirm({
        title: `Tambah ${name} ke vendor?`,
        message: 'Supplier ini akan disalin sebagai vendor baru.',
        confirmText: 'Ya, tambah',
    });
    if (!ok) {
        return;
    }
    try {
        await web.post('/vendors', { name }, { block: true });
        toast.success('Supplier ditambah ke vendor.');
        row.is_vendor = true;
        if (detail.value && detail.value.id === row.id) {
            detail.value.is_vendor = true;
        }
        if (activeRow.value && activeRow.value.id === row.id) {
            activeRow.value.is_vendor = true;
        }
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal menambah vendor.');
    }
}

query.fetch();
</script>

<template>
    <AppLayout>
        <PageHeader :title="title">
            <template #actions>
                <Button variant="outline" size="sm" @click="copyRows(mainExportRows, ['name', 'phone', 'email', 'city'], 'supplier')"><Copy /> Salin</Button>
            </template>
        </PageHeader>
        <TableToolbar v-model="searchBox" placeholder="Cari nama / email / telepon..." @search="query.setSearch">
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
            clickable
            empty-title="Supplier tidak ditemukan"
            empty-message="Ubah kata kunci pencarian."
            @update:page="query.setPage"
            @update:per-page="query.setPerPage"
            @row-click="openDetail"
        >
            <template #cell-name="{ row }"><b>{{ vendorName(row) }}</b></template>
            <template #cell-phone="{ row }">{{ row.phone || row.mobile || '-' }}</template>
            <template #cell-email="{ row }">{{ row.email || '-' }}</template>
            <template #cell-city="{ row }">{{ row.city || '-' }}</template>
            <template #actions="{ row }">
                <div class="flex justify-end gap-1">
                    <Button v-if="row.is_vendor" variant="ghost" size="sm" disabled title="Sudah menjadi vendor"><Check /></Button>
                    <Button v-else variant="outline" size="sm" title="Salin ke vendor" @click="sendToVendor(row)"><Share /></Button>
                </div>
            </template>
        </DataTable>
        <AppModal v-model:open="detailOpen" :title="`Supplier: ${vendorName(detail ?? activeRow ?? {})}`" size="md">
            <div v-if="detailLoading" class="space-y-2">
                <div v-for="n in 5" :key="n" class="h-4 animate-pulse rounded bg-slate-100" />
            </div>
            <div v-else class="space-y-1 text-sm">
                <p><b>Nama:</b> {{ vendorName(detail ?? {}) }}</p>
                <p><b>Telepon:</b> {{ detail?.phone || detail?.mobile || '-' }}</p>
                <p><b>Email:</b> {{ detail?.email || '-' }}</p>
                <p><b>Website:</b> {{ detail?.website || '-' }}</p>
                <p><b>Alamat:</b> {{ [detail?.street, detail?.street2].filter(Boolean).join(', ') || '-' }}</p>
                <p><b>Kota:</b> {{ [detail?.city, detail?.zip].filter(Boolean).join(' ') || '-' }}</p>
                <p><b>Negara:</b> {{ odooName(detail?.country_id) }}</p>
                <p><b>NPWP/VAT:</b> {{ detail?.vat || '-' }}</p>
            </div>
            <template #footer>
                <Button variant="ghost" @click="detailOpen = false">Tutup</Button>
                <Button variant="outline" @click="copyText(contactText, 'Kontak supplier disalin ke clipboard.')"><Copy /> Salin Kontak</Button>
            </template>
        </AppModal>
    </AppLayout>
</template>
