<script setup>
import { computed, ref } from 'vue';
import { ChartColumn, Copy, CopyPlus, FileSpreadsheet, ListTree, Plus, Printer, RefreshCw, Save, Table, Trash2 } from '@lucide/vue';
import AppLayout from '@/components/AppLayout.vue';
import PageHeader from '@/components/PageHeader.vue';
import DataTable from '@/components/DataTable.vue';
import AppModal from '@/components/AppModal.vue';
import TableToolbar from '@/components/TableToolbar.vue';
import FormField from '@/components/FormField.vue';
import DatePicker from '@/components/DatePicker.vue';
import Button from '@/components/ui/Button.vue';
import Card from '@/components/ui/Card.vue';
import Input from '@/components/ui/Input.vue';
import Textarea from '@/components/ui/Textarea.vue';
import { useTableQuery } from '@/composables/useTableQuery';
import { useConfirm } from '@/composables/useConfirm';
import { useToast } from '@/composables/useToast';
import api from '@/lib/web';
import { copyRows } from '@/lib/export';
import { formatBerat, formatDate } from '@/lib/format';
import AparGroupedByArea from './partials/AparGroupedByArea.vue';
import { expiredClass, formatMasa } from './partials/aparStatus';

const props = defineProps({
    title: { type: String, default: 'APAR' },
    filters: { type: Object, default: () => ({}) },
});

const toast = useToast();
const { confirm } = useConfirm();
const query = useTableQuery((p) => api.get('/apars', { params: p }), {
    search: props.filters.search ?? '',
    page: Number(props.filters.page ?? 1),
});
const selected = ref([]);
const searchBox = ref(props.filters.search ?? '');

// Tampilan Per Area: grouping semua APAR terfilter dari endpoint khusus
// (mengikuti kata kunci pencarian yang sama dengan tabel). Dimuat lazy
// saat pertama dibuka, lalu ikut ter-refresh setiap ada perubahan data.
const viewMode = ref('grouped');
const groupedRows = ref([]);
const groupedLoading = ref(false);
const groupedError = ref('');
const groupedLoaded = ref(false);
let groupedRun = 0;
let groupedDebounce = null;

async function fetchGrouped(search = searchBox.value) {
    const run = ++groupedRun;
    groupedLoaded.value = true;
    groupedLoading.value = true;
    groupedError.value = '';
    try {
        const res = await api.get('/apars/grouped', {
            params: { search: search ?? '' },
            silent: true,
        });
        if (run !== groupedRun) {
            return;
        }
        groupedRows.value = res.data?.data ?? [];
    } catch (e) {
        if (run !== groupedRun) {
            return;
        }
        groupedRows.value = [];
        groupedError.value = e.response?.data?.message ?? 'Gagal memuat data per area.';
        toast.error(groupedError.value);
    } finally {
        if (run === groupedRun) {
            groupedLoading.value = false;
        }
    }
}

function setView(mode) {
    viewMode.value = mode;
    if (mode === 'grouped') {
        fetchGrouped();
    }
}

function onSearch(value) {
    query.setSearch(value);
    clearTimeout(groupedDebounce);
    groupedDebounce = setTimeout(() => {
        if (groupedLoaded.value) {
            fetchGrouped(value);
        }
    }, 1000);
}

function refreshCurrent() {
    if (viewMode.value === 'grouped') {
        fetchGrouped();
    } else {
        query.fetch();
    }
}

function refreshAfterChange() {
    query.fetch();
    if (groupedLoaded.value) {
        fetchGrouped();
    }
}

const columns = [
    { key: 'area', label: 'Area' },
    { key: 'jadwal', label: 'Jadwal', mono: true },
    { key: 'masa', label: 'Masa', align: 'center', sortable: false },
    { key: 'expired', label: 'Expired', mono: true },
    { key: 'isi', label: 'Isi', align: 'right', sortable: false },
    { key: 'jenis', label: 'Jenis', sortable: false },
    { key: 'desc', label: 'Deskripsi', wrap: true, maxWidth: '260px', sortable: false },
];

// Default urut area (dari API); klik header Area/Jadwal/Expired untuk sort.
const sortState = ref({ key: 'area', dir: 'asc' });

function onSort(key) {
    if (sortState.value.key === key) {
        sortState.value.dir = sortState.value.dir === 'asc' ? 'desc' : 'asc';
    } else {
        sortState.value = { key, dir: 'asc' };
    }
    query.setFilters({ sort: sortState.value.key, direction: sortState.value.dir });
}

const perPageOptions = [10, 25, 50, 100, 200];

const exportRows = computed(() =>
    query.rows.value.map((r) => ({
        area: r.area ?? '',
        jadwal: r.jadwal ?? '',
        masa: formatMasa(r.masa),
        expired: r.expired ?? '',
        isi: `${r.isi ?? 0} Kg`,
        jenis: r.jenis ?? '',
        desc: r.desc ?? '',
    })),
);

const modalOpen = ref(false);
const isEdit = ref(false);
const editId = ref(null);
const form = ref(emptyForm());
const errors = ref({});

function emptyForm() {
    return { area: '', jadwal: '', masa: 0, isi: 0, jenis: '', desc: '' };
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
        area: row.area ?? '',
        jadwal: row.jadwal ?? '',
        masa: row.masa ?? '',
        isi: row.isi ?? '',
        jenis: row.jenis ?? '',
        desc: row.desc ?? '',
    };
    errors.value = {};
    modalOpen.value = true;
}

async function save() {
    errors.value = {};
    try {
        if (isEdit.value) {
            await api.put(`/apars/${editId.value}`, { ...form.value }, { block: true, silent: true });
            toast.success('APAR diperbarui.');
        } else {
            await api.post('/apars', { ...form.value }, { block: true, silent: true });
            toast.success('APAR ditambahkan.');
        }
        modalOpen.value = false;
        refreshAfterChange();
    } catch (e) {
        if (e.response?.status === 422) {
            errors.value = e.response.data?.errors ?? {};
            toast.error(e.response.data?.message ?? 'Periksa kembali isian APAR.');
        } else {
            toast.error(e.response?.data?.message ?? 'Gagal menyimpan APAR.');
        }
    }
}

async function duplicateRow(row) {
    const ok = await confirm({
        title: 'Duplikasi APAR?',
        message: `Salin data APAR di ${row.area}.`,
        confirmText: 'Ya, duplikasi',
    });
    if (!ok) {
        return;
    }
    try {
        await api.post(`/apars/${row.id}/duplicate`, {}, { block: true, silent: true });
        toast.success('APAR diduplikasi.');
        refreshAfterChange();
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal menduplikasi APAR.');
    }
}

async function deleteBatch() {
    if (selected.value.length === 0) {
        toast.warning('Pilih minimal 1 data untuk dihapus.');
        return;
    }
    const ok = await confirm({
        title: `Hapus ${selected.value.length} APAR?`,
        message: 'Data yang dihapus tidak dapat dikembalikan.',
        confirmText: 'Ya, hapus',
        tone: 'destructive',
    });
    if (!ok) {
        return;
    }
    try {
        await api.delete('/apars', { data: { ids: selected.value.map(Number) }, block: true, silent: true });
        toast.success('APAR dihapus.');
        selected.value = [];
        refreshAfterChange();
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal menghapus APAR.');
    }
}

const statsOpen = ref(false);
const statsLoading = ref(false);
const statsError = ref('');
const stats = ref({ total: 0, expired: 0, expiring_soon: 0, areas: [] });

async function loadStats() {
    statsLoading.value = true;
    statsError.value = '';
    try {
        const res = await api.get('/apars/stats', { silent: true });
        stats.value = res.data?.data ?? { total: 0, expired: 0, expiring_soon: 0, areas: [] };
    } catch (e) {
        statsError.value = e.response?.data?.message ?? 'Gagal memuat statistik APAR.';
        toast.error(statsError.value);
    } finally {
        statsLoading.value = false;
    }
}

function toggleStats() {
    statsOpen.value = !statsOpen.value;
    if (statsOpen.value) {
        loadStats();
    }
}

query.fetch();
if (viewMode.value === 'grouped') {
    fetchGrouped();
}
</script>

<template>
    <AppLayout>
        <PageHeader :title="title">
            <template #actions>
                <Button size="sm" :variant="statsOpen ? 'secondary' : 'outline'" @click="toggleStats"><ChartColumn /> Stats</Button>
                <Button v-if="viewMode === 'table'" variant="outline" size="sm" @click="copyRows(exportRows, ['area', 'jadwal', 'masa', 'expired', 'isi', 'jenis', 'desc'], 'APAR')"><Copy /> Salin</Button>
                <Button v-if="viewMode === 'table'" variant="outline" size="sm" as="a" :href="selected.length ? `/apars/print-bulk?ids=${selected.join(',')}` : undefined" :disabled="selected.length === 0" target="_blank" rel="noopener"><Printer /> Print Terpilih{{ selected.length ? ` (${selected.length})` : '' }}</Button>
                <Button v-if="viewMode === 'table'" variant="outline" size="sm" as="a" :href="selected.length ? `/apars/export-excel?ids=${selected.join(',')}` : undefined" :disabled="selected.length === 0"><FileSpreadsheet /> Excel Terpilih{{ selected.length ? ` (${selected.length})` : '' }}</Button>
                <Button v-if="viewMode === 'table'" variant="destructive" size="sm" :disabled="selected.length === 0" @click="deleteBatch"><Trash2 /> Hapus Terpilih{{ selected.length ? ` (${selected.length})` : '' }}</Button>
                <Button size="sm" @click="openAdd"><Plus /> Tambah</Button>
            </template>
        </PageHeader>
        <div class="space-y-4">
            <Card v-if="statsOpen" class="p-4">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-sm font-semibold">Statistik APAR</p>
                    <Button variant="ghost" size="sm" title="Segarkan statistik" @click="loadStats"><RefreshCw /></Button>
                </div>
                <div class="mt-3 grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div class="rounded-md border p-3">
                        <p class="text-xs uppercase tracking-wide text-muted-foreground">Total APAR</p>
                        <p class="mt-1 text-xl font-semibold">{{ stats.total }}</p>
                    </div>
                    <div class="rounded-md border p-3">
                        <p class="text-xs uppercase tracking-wide text-muted-foreground">Sudah Expired</p>
                        <p class="mt-1 text-xl font-semibold" :class="stats.expired > 0 ? 'text-red-600' : ''">{{ stats.expired }}</p>
                    </div>
                    <div class="rounded-md border p-3">
                        <p class="text-xs uppercase tracking-wide text-muted-foreground">Expired &lt; 3 Bulan</p>
                        <p class="mt-1 text-xl font-semibold" :class="stats.expiring_soon > 0 ? 'text-amber-600' : ''">{{ stats.expiring_soon }}</p>
                    </div>
                    <div class="rounded-md border p-3">
                        <p class="text-xs uppercase tracking-wide text-muted-foreground">Total Area</p>
                        <p class="mt-1 text-xl font-semibold">{{ stats.areas.length }}</p>
                    </div>
                </div>
                <div class="mt-4 border-t pt-3">
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Per Area</p>
                    <div v-if="statsLoading" class="mt-2 space-y-2">
                        <div v-for="n in 3" :key="n" class="h-4 animate-pulse rounded bg-slate-100" />
                    </div>
                    <p v-else-if="statsError" class="mt-2 text-sm text-destructive">{{ statsError }}</p>
                    <p v-else-if="stats.areas.length === 0" class="mt-2 text-sm text-muted-foreground">Belum ada data APAR.</p>
                    <div v-else class="mt-2 divide-y">
                        <div v-for="row in stats.areas" :key="row.area" class="flex flex-wrap items-center gap-x-4 gap-y-1 py-2 text-sm">
                            <span class="min-w-40 flex-1 font-medium">{{ row.area || '-' }}</span>
                            <span>Total <b>{{ row.total }}</b></span>
                            <span :class="row.expired > 0 ? 'font-semibold text-red-600' : ''">Expired <b>{{ row.expired }}</b></span>
                            <span :class="row.expiring_soon > 0 ? 'font-semibold text-amber-600' : ''">&lt; 3 Bulan <b>{{ row.expiring_soon }}</b></span>
                        </div>
                    </div>
                </div>
            </Card>
            <TableToolbar v-model="searchBox" placeholder="Cari area, jenis, deskripsi..." @search="onSearch">
                <Button variant="outline" size="sm" @click="refreshCurrent"><RefreshCw /> Segarkan</Button>
                <Button :variant="viewMode === 'table' ? 'secondary' : 'outline'" size="sm" @click="setView('table')"><Table /> Tabel</Button>
                <Button :variant="viewMode === 'grouped' ? 'secondary' : 'outline'" size="sm" @click="setView('grouped')"><ListTree /> Per Area</Button>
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
                sortable
                clickable
                empty-title="Data APAR tidak ditemukan"
                empty-message="Ubah kata kunci pencarian atau tambah data baru."
                @update:page="query.setPage"
                @update:per-page="query.setPerPage"
                @update:selected="selected = $event"
                @sort="onSort"
                @row-click="openEdit"
            >
                <template #cell-area="{ row }"><b>{{ row.area }}</b></template>
                <template #cell-jadwal="{ row }">{{ formatDate(row.jadwal) }}</template>
                <template #cell-masa="{ row }">{{ formatMasa(row.masa) }}</template>
                <template #cell-expired="{ row }"><span :class="expiredClass(row.expired)">{{ formatDate(row.expired) }}</span></template>
                <template #cell-isi="{ row }">{{ formatBerat(row.isi) }}</template>
                <template #cell-jenis="{ row }">{{ row.jenis || '-' }}</template>
                <template #cell-desc="{ row }">{{ row.desc || '-' }}</template>
                <template #actions="{ row }">
                    <div class="flex justify-end gap-1" @click.stop>
                        <Button variant="ghost" size="sm" as="a" title="Cetak form pemeriksaan" :href="`/apars/${row.id}/print`" target="_blank" rel="noopener"><Printer /></Button>
                        <Button variant="ghost" size="sm" title="Duplikasi" @click="duplicateRow(row)"><CopyPlus /></Button>
                    </div>
                </template>
            </DataTable>
            <AparGroupedByArea
                v-else
                :rows="groupedRows"
                :loading="groupedLoading"
                :error="groupedError"
                @edit="openEdit"
                @duplicate="duplicateRow"
                @retry="() => fetchGrouped()"
            />
        </div>
        <AppModal v-model:open="modalOpen" :title="isEdit ? 'Edit APAR' : 'Tambah APAR'" size="md" persistent>
            <div class="grid gap-3 sm:grid-cols-2">
                <FormField label="Area" required :error="errors.area?.[0]">
                    <Input v-model="form.area" maxlength="50" placeholder="Nama area..." />
                </FormField>
                <FormField label="Jenis" :error="errors.jenis?.[0]">
                    <Input v-model="form.jenis" maxlength="50" placeholder="Jenis APAR..." />
                </FormField>
                <FormField label="Jadwal" required :error="errors.jadwal?.[0]">
                    <DatePicker v-model="form.jadwal" placeholder="Pilih jadwal..." />
                </FormField>
                <FormField label="Masa (bulan)" :error="errors.masa?.[0]">
                    <Input v-model.number="form.masa" type="number" min="0" step="1" placeholder="0" />
                </FormField>
                <FormField label="Isi (kg)" :error="errors.isi?.[0]">
                    <Input v-model.number="form.isi" type="number" min="0" step="1" placeholder="0" />
                </FormField>
                <FormField label="Deskripsi" :error="errors.desc?.[0]" class="sm:col-span-2">
                    <Textarea v-model="form.desc" rows="2" maxlength="255" placeholder="Deskripsi APAR..." />
                </FormField>
            </div>
            <template #footer>
                <Button variant="ghost" @click="modalOpen = false">Batal</Button>
                <Button @click="save"><Save /> Simpan</Button>
            </template>
        </AppModal>
    </AppLayout>
</template>
