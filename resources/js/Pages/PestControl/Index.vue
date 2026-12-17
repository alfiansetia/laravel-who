<script setup>
import { computed, ref } from 'vue';
import { CalendarDays, Copy, Eye, Pencil, Plus, RefreshCw, Save, Table, Trash2, X } from '@lucide/vue';
import AppLayout from '@/components/AppLayout.vue';
import PageHeader from '@/components/PageHeader.vue';
import DataTable from '@/components/DataTable.vue';
import AppModal from '@/components/AppModal.vue';
import TableToolbar from '@/components/TableToolbar.vue';
import FormField from '@/components/FormField.vue';
import DatePicker from '@/components/DatePicker.vue';
import FileInput from '@/components/FileInput.vue';
import EmptyState from '@/components/EmptyState.vue';
import PestControlYearCalendar from './partials/PestControlYearCalendar.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Textarea from '@/components/ui/Textarea.vue';
import { useTableQuery } from '@/composables/useTableQuery';
import { useConfirm } from '@/composables/useConfirm';
import { useToast } from '@/composables/useToast';
import api from '@/lib/web';
import { copyRows } from '@/lib/export';
import { formatDate } from '@/lib/format';

const props = defineProps({
    title: { type: String, default: 'Pest Control' },
    filters: { type: Object, default: () => ({}) },
});

const toast = useToast();
const { confirm } = useConfirm();
const query = useTableQuery((p) => api.get('/pest-controls', { params: p }), {
    search: props.filters.search ?? '',
    page: Number(props.filters.page ?? 1),
});
const selected = ref([]);
const searchBox = ref(props.filters.search ?? '');

// Tampilan Kalender: data per tahun dari endpoint khusus (mengikuti kata
// kunci pencarian yang sama dengan tabel). Dimuat lazy saat pertama dibuka.
const viewMode = ref('calendar');
const calendarMode = ref('month');
const initialYear = Number(props.filters.year);
const calendarYear = ref(
    Number.isInteger(initialYear) && initialYear >= 1970 && initialYear <= 2100
        ? initialYear
        : new Date().getFullYear(),
);
const calendarRows = ref([]);
const calendarLoading = ref(false);
const calendarError = ref('');
const calendarLoaded = ref(false);
let calendarRun = 0;
let calendarDebounce = null;

async function fetchCalendar(search = searchBox.value) {
    const run = ++calendarRun;
    calendarLoaded.value = true;
    calendarLoading.value = true;
    calendarError.value = '';
    try {
        const res = await api.get('/pest-controls/calendar', {
            params: { year: calendarYear.value, search: search ?? '' },
            silent: true,
        });
        if (run !== calendarRun) {
            return;
        }
        calendarRows.value = res.data?.data ?? [];
    } catch (e) {
        if (run !== calendarRun) {
            return;
        }
        calendarRows.value = [];
        calendarError.value = e.response?.data?.message ?? 'Gagal memuat kalender.';
        toast.error(calendarError.value);
    } finally {
        if (run === calendarRun) {
            calendarLoading.value = false;
        }
    }
}

function setView(mode) {
    viewMode.value = mode;
    if (mode === 'calendar') {
        fetchCalendar();
    }
}

function setCalendarYear(year) {
    const next = Math.min(2100, Math.max(1970, Number(year)));
    if (!Number.isInteger(next) || next === calendarYear.value) {
        return;
    }
    calendarYear.value = next;
    fetchCalendar();
}

function onSearch(value) {
    query.setSearch(value);
    clearTimeout(calendarDebounce);
    calendarDebounce = setTimeout(() => {
        if (calendarLoaded.value) {
            fetchCalendar(value);
        }
    }, 1000);
}

function refreshCurrent() {
    if (viewMode.value === 'calendar') {
        fetchCalendar();
    } else {
        query.fetch();
    }
}

function refreshAfterChange() {
    query.fetch();
    if (calendarLoaded.value) {
        fetchCalendar();
    }
}

const columns = [
    { key: 'date', label: 'Tanggal', mono: true },
    { key: 'area', label: 'Area' },
    { key: 'desc', label: 'Deskripsi', wrap: true, maxWidth: '260px' },
    { key: 'attachment', label: 'Lampiran' },
];
const perPageOptions = [10, 25, 50, 100, 200];

const exportRows = computed(() =>
    query.rows.value.map((r) => ({
        date: r.date ?? '',
        area: r.area ?? '',
        desc: r.desc ?? '',
        attachment: r.attachment ?? '',
    })),
);

const modalOpen = ref(false);
const isEdit = ref(false);
const editId = ref(null);
const form = ref(emptyForm());
const errors = ref({});

const newFile = ref(null);
const existingAttachment = ref('');
const removeAttachment = ref(false);

function emptyForm() {
    return { date: '', area: '', desc: '' };
}

function resetFileState() {
    newFile.value = null;
    existingAttachment.value = '';
    removeAttachment.value = false;
}

function openAdd(date = '') {
    isEdit.value = false;
    editId.value = null;
    form.value = emptyForm();
    if (typeof date === 'string' && date) {
        form.value.date = date;
    }
    errors.value = {};
    resetFileState();
    modalOpen.value = true;
}

function openEdit(row) {
    isEdit.value = true;
    editId.value = row.id;
    form.value = {
        date: row.date ?? '',
        area: row.area ?? '',
        desc: row.desc ?? '',
    };
    errors.value = {};
    resetFileState();
    existingAttachment.value = row.attachment ?? '';
    modalOpen.value = true;
}

const previewOpen = ref(false);
const previewRow = ref(null);

function openPreview(row) {
    if (!row.attachment) {
        toast.warning('Tidak ada lampiran.');
        return;
    }
    previewRow.value = row;
    previewOpen.value = true;
}

function openFileTab(row) {
    if (!row?.attachment) {
        toast.warning('Tidak ada lampiran.');
        return;
    }
    window.open(`/pest-controls/${row.id}`, '_blank');
}

// Detail kalender: klik hari menampilkan record tanggal itu, klik judul
// bulan menampilkan semua record bulan itu (dikelompokkan per tanggal).
const detailOpen = ref(false);
const detailTitle = ref('');
const detailRows = ref([]);
const detailDefaultDate = ref('');
const detailGroups = computed(() => {
    const groups = new Map();
    for (const row of detailRows.value) {
        const key = String(row.date ?? '').slice(0, 10);
        if (!groups.has(key)) {
            groups.set(key, []);
        }
        groups.get(key).push(row);
    }
    return [...groups.entries()].map(([date, rows]) => ({ date, rows }));
});

function openDayDetail(detail) {
    detailTitle.value = detail.label;
    detailRows.value = detail.rows ?? [];
    detailDefaultDate.value = detail.date ?? '';
    detailOpen.value = true;
}

function openMonthDetail(detail) {
    detailTitle.value = detail.label;
    detailRows.value = detail.rows ?? [];
    detailDefaultDate.value = `${calendarYear.value}-${String(detail.month + 1).padStart(2, '0')}-01`;
    detailOpen.value = true;
}

function editFromDetail(row) {
    detailOpen.value = false;
    openEdit(row);
}

function openAddFromDetail() {
    detailOpen.value = false;
    openAdd(detailDefaultDate.value);
}

async function save() {
    errors.value = {};
    const fd = new FormData();
    fd.append('date', form.value.date ?? '');
    fd.append('area', form.value.area ?? '');
    fd.append('desc', form.value.desc ?? '');
    if (newFile.value) {
        fd.append('attachment', newFile.value);
    } else if (isEdit.value && removeAttachment.value) {
        fd.append('remove_attachment', '1');
    }
    const opts = { block: true, silent: true, headers: { 'Content-Type': 'multipart/form-data' } };
    try {
        if (isEdit.value) {
            fd.append('_method', 'PUT');
            await api.post(`/pest-controls/${editId.value}`, fd, opts);
            toast.success('Pest Control diperbarui.');
        } else {
            await api.post('/pest-controls', fd, opts);
            toast.success('Pest Control ditambahkan.');
        }
        modalOpen.value = false;
        refreshAfterChange();
    } catch (e) {
        if (e.response?.status === 422) {
            errors.value = e.response.data?.errors ?? {};
            toast.error(e.response.data?.message ?? 'Periksa kembali isian Pest Control.');
        } else {
            toast.error(e.response?.data?.message ?? 'Gagal menyimpan Pest Control.');
        }
    }
}

async function deleteBatch() {
    if (selected.value.length === 0) {
        toast.warning('Pilih minimal 1 data untuk dihapus.');
        return;
    }
    const ok = await confirm({
        title: `Hapus ${selected.value.length} Pest Control?`,
        message: 'Data dan lampiran di S3 ikut dihapus.',
        confirmText: 'Ya, hapus',
        tone: 'destructive',
    });
    if (!ok) {
        return;
    }
    try {
        await api.delete('/pest-controls', { data: { ids: selected.value.map(Number) }, block: true, silent: true });
        toast.success('Pest Control dihapus.');
        selected.value = [];
        refreshAfterChange();
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal menghapus Pest Control.');
    }
}

query.fetch();
if (viewMode.value === 'calendar') {
    fetchCalendar();
}
</script>

<template>
    <AppLayout>
        <PageHeader :title="title">
            <template #actions>
                <Button v-if="viewMode === 'table'" variant="outline" size="sm" @click="copyRows(exportRows, ['date', 'area', 'desc', 'attachment'], 'PestControl')"><Copy /> Salin</Button>
                <Button v-if="viewMode === 'table'" variant="destructive" size="sm" :disabled="selected.length === 0" @click="deleteBatch"><Trash2 /> Hapus Terpilih{{ selected.length ? ` (${selected.length})` : '' }}</Button>
                <Button size="sm" @click="openAdd()"><Plus /> Tambah</Button>
            </template>
        </PageHeader>
        <div class="space-y-4">
            <TableToolbar v-model="searchBox" placeholder="Cari area, deskripsi, lampiran, tanggal..." @search="onSearch">
                <Button variant="outline" size="sm" @click="refreshCurrent"><RefreshCw /> Segarkan</Button>
                <Button :variant="viewMode === 'table' ? 'secondary' : 'outline'" size="sm" @click="setView('table')"><Table /> Tabel</Button>
                <Button :variant="viewMode === 'calendar' ? 'secondary' : 'outline'" size="sm" @click="setView('calendar')"><CalendarDays /> Kalender</Button>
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
                clickable
                empty-title="Data Pest Control tidak ditemukan"
                empty-message="Ubah kata kunci pencarian atau tambah data baru."
                @update:page="query.setPage"
                @update:per-page="query.setPerPage"
                @update:selected="selected = $event"
                @row-click="openEdit"
            >
                <template #cell-date="{ row }">{{ formatDate(row.date) }}</template>
                <template #cell-area="{ row }"><b>{{ row.area || '-' }}</b></template>
                <template #cell-desc="{ row }">{{ row.desc || '-' }}</template>
                <template #cell-attachment="{ row }">
                    <div v-if="row.attachment" class="flex items-center gap-1" @click.stop>
                        <span class="max-w-44 truncate" :title="row.attachment">{{ row.attachment }}</span>
                        <Button variant="ghost" size="sm" title="Pratinjau lampiran" @click="openPreview(row)"><Eye /></Button>
                    </div>
                    <span v-else>-</span>
                </template>
            </DataTable>
            <PestControlYearCalendar
                v-else
                :year="calendarYear"
                :mode="calendarMode"
                :rows="calendarRows"
                :loading="calendarLoading"
                :error="calendarError"
                @update:year="setCalendarYear"
                @update:mode="calendarMode = $event"
                @retry="() => fetchCalendar()"
                @select-day="openDayDetail"
                @select-month="openMonthDetail"
            />
        </div>
        <AppModal v-model:open="modalOpen" :title="isEdit ? 'Edit Pest Control' : 'Tambah Pest Control'" size="md" persistent>
            <div class="grid gap-3 sm:grid-cols-2">
                <FormField label="Tanggal" required :error="errors.date?.[0]">
                    <DatePicker v-model="form.date" placeholder="Pilih tanggal..." />
                </FormField>
                <FormField label="Area" :error="errors.area?.[0]">
                    <Input v-model="form.area" maxlength="100" placeholder="Nama area..." />
                </FormField>
                <FormField label="Deskripsi" :error="errors.desc?.[0]" class="sm:col-span-2">
                    <Textarea v-model="form.desc" rows="2" maxlength="255" placeholder="Deskripsi pest control..." />
                </FormField>
                <FormField label="Lampiran (jpg/png/webp/pdf, maks 20MB)" :error="errors.attachment?.[0]" class="sm:col-span-2">
                    <div v-if="existingAttachment && !removeAttachment && !newFile" class="mb-2 flex items-center justify-between gap-2 rounded-md border bg-slate-50 px-2 py-1.5 text-xs">
                        <span class="min-w-0 truncate font-medium">{{ existingAttachment }}</span>
                        <span class="flex shrink-0 items-center gap-1">
                            <button type="button" title="Pratinjau lampiran" class="rounded p-1 text-muted-foreground hover:bg-accent hover:text-accent-foreground" @click="openFileTab({ id: editId, attachment: existingAttachment })"><Eye class="size-3.5" /></button>
                            <button type="button" title="Hapus lampiran" class="rounded p-1 text-muted-foreground hover:bg-accent hover:text-accent-foreground" @click="removeAttachment = true"><X class="size-3.5" /></button>
                        </span>
                    </div>
                    <p v-else-if="removeAttachment && !newFile" class="mb-2 text-xs text-muted-foreground">Lampiran akan dihapus saat disimpan. <button type="button" class="underline" @click="removeAttachment = false">Urungkan</button></p>
                    <FileInput v-model="newFile" accept="image/jpeg,image/png,image/webp,application/pdf" accept-label="jpg / png / webp / pdf" :max-size="20 * 1024 * 1024" />
                    <p v-if="existingAttachment && newFile" class="mt-1 text-xs text-muted-foreground">File baru menggantikan lampiran saat ini (lama dihapus dari S3/R2).</p>
                </FormField>
            </div>
            <template #footer>
                <Button variant="ghost" @click="modalOpen = false">Batal</Button>
                <Button @click="save"><Save /> Simpan</Button>
            </template>
        </AppModal>
        <AppModal v-model:open="detailOpen" :title="detailTitle" size="md">
            <div v-if="detailRows.length" class="space-y-4">
                <div v-for="group in detailGroups" :key="group.date" class="space-y-2">
                    <p v-if="detailGroups.length > 1" class="text-xs font-semibold text-muted-foreground">{{ formatDate(group.date) }}</p>
                    <div v-for="row in group.rows" :key="row.id" class="flex items-start justify-between gap-3 rounded-md border px-3 py-2">
                        <div class="min-w-0">
                            <p class="font-semibold">{{ row.area || '-' }}</p>
                            <p class="break-words text-sm text-muted-foreground">{{ row.desc || '-' }}</p>
                            <p v-if="row.attachment" class="mt-1 max-w-full truncate text-xs" :title="row.attachment">{{ row.attachment }}</p>
                        </div>
                        <div class="flex shrink-0 gap-1">
                            <Button v-if="row.attachment" variant="ghost" size="sm" title="Pratinjau lampiran" @click="openPreview(row)"><Eye /></Button>
                            <Button variant="ghost" size="sm" title="Edit" @click="editFromDetail(row)"><Pencil /></Button>
                        </div>
                    </div>
                </div>
            </div>
            <EmptyState
                v-else
                :icon="CalendarDays"
                title="Tidak ada jadwal"
                :message="`Tidak ada data pest control pada ${detailTitle}.`"
            />
            <template #footer>
                <Button variant="ghost" @click="detailOpen = false">Tutup</Button>
                <Button @click="openAddFromDetail"><Plus /> Tambah Data</Button>
            </template>
        </AppModal>
        <AppModal v-model:open="previewOpen" :title="`Lampiran ${previewRow?.attachment ?? ''}`" size="lg">
            <div v-if="previewRow?.is_pdf" class="h-[60vh]">
                <embed :src="`/pest-controls/${previewRow.id}`" type="application/pdf" class="size-full rounded border" />
            </div>
            <img v-else :src="`/pest-controls/${previewRow?.id}`" :alt="previewRow?.attachment" class="max-h-[60vh] w-full rounded border object-contain" />
            <template #footer>
                <Button variant="ghost" @click="previewOpen = false">Tutup</Button>
                <Button variant="outline" @click="openFileTab(previewRow)">Buka Tab Baru</Button>
            </template>
        </AppModal>
    </AppLayout>
</template>
