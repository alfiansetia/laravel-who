<script setup>
import { computed, ref } from 'vue';
import { Copy, Plus, Trash2 } from '@lucide/vue';
import AppLayout from '@/components/AppLayout.vue';
import AppModal from '@/components/AppModal.vue';
import CurrencyInput from '@/components/CurrencyInput.vue';
import DataTable from '@/components/DataTable.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import Button from '@/components/ui/Button.vue';
import Card from '@/components/ui/Card.vue';
import Input from '@/components/ui/Input.vue';
import { useToast } from '@/composables/useToast';
import { parseNumID } from '@/lib/format';
import SoNilaiPicker from './partials/SoNilaiPicker.vue';

const props = defineProps({
    title: { type: String, default: 'Kalkulator Nilai' },
});

const toast = useToast();

let seq = 0;

function newRow(overrides = {}) {
    seq += 1;
    return {
        id: seq,
        totalNilai: '0',
        jumlahTotal: 1,
        jumlahKirim: 1,
        persenPajak: 11,
        pengali: 1,
        hitung: true,
        so: '',
        code: '',
        name: '',
        ...overrides,
    };
}

const rows = ref([]);
const soModalOpen = ref(false);
const soPickerRef = ref(null);

const manualForm = ref({
    totalNilai: '',
    jumlahTotal: 1,
    jumlahKirim: 1,
    samakan: true,
    persenPajak: 11,
});

function formatRupiah(angka) {
    return `Rp ${Math.round(angka).toLocaleString('id-ID', { maximumFractionDigits: 0 })}`;
}

function formatGrouped(n) {
    return Math.round(n).toLocaleString('id-ID', { maximumFractionDigits: 0 });
}

function rowTotal(row) {
    const totalNilai = parseNumID(row.totalNilai);
    const jumlahTotal = parseNumID(row.jumlahTotal, 1) || 1;
    const jumlahKirim = parseNumID(row.jumlahKirim);
    const persenPajak = parseNumID(row.persenPajak);
    return ((totalNilai / jumlahTotal) * jumlahKirim * (1 + persenPajak / 100)) || 0;
}

function rowSubtotal(row) {
    return rowTotal(row) * (parseNumID(row.pengali, 1) || 0);
}

const grandTotal = computed(() => rows.value.filter((r) => r.hitung).reduce((sum, r) => sum + rowSubtotal(r), 0));

function onManualTotal() {
    if (manualForm.value.samakan) {
        manualForm.value.jumlahKirim = manualForm.value.jumlahTotal;
    }
}

function addManual() {
    const totalNilai = parseNumID(manualForm.value.totalNilai);
    if (totalNilai <= 0) {
        toast.warning('Isi Total Nilai dulu.');
        return;
    }
    const jumlahTotal = parseNumID(manualForm.value.jumlahTotal, 1) || 1;
    const jumlahKirim = manualForm.value.samakan ? jumlahTotal : parseNumID(manualForm.value.jumlahKirim);
    rows.value.push(newRow({
        totalNilai: formatGrouped(totalNilai),
        jumlahTotal,
        jumlahKirim,
        persenPajak: parseNumID(manualForm.value.persenPajak),
    }));
    manualForm.value = { totalNilai: '', jumlahTotal: 1, jumlahKirim: 1, samakan: true, persenPajak: 11 };
    toast.success('Baris manual masuk tabel nilai.');
}

function appendFromSo(items) {
    if (items.length === 0) {
        return;
    }
    // Gabung semua item terpilih jadi 1 baris: totalNilai = jumlah
    // nilai kirim sebelum pajak, qty fix 1/1, pajak ikut panel SO.
    const preTax = items.reduce((sum, it) => {
        const qty = Number(it.jumlahTotal) || 1;
        return sum + (Number(it.totalNilai) / qty) * Number(it.jumlahKirim);
    }, 0);
    const pajak = items[0].persenPajak ?? 11;
    const codes = items.map((it) => it.code).filter(Boolean);
    rows.value.push(newRow({
        totalNilai: formatGrouped(preTax),
        jumlahTotal: 1,
        jumlahKirim: 1,
        persenPajak: pajak,
        so: items[0].so ?? '',
        code: '',
        name: `${items.length} item${codes.length ? `: ${codes.join(', ')}` : ''}`,
    }));
    soModalOpen.value = false;
    soPickerRef.value?.resetPicker?.();
    toast.success(`${items.length} item digabung jadi 1 baris (${formatRupiah(preTax * (1 + pajak / 100))}).`);
}

function duplicateRow(id) {
    const src = rows.value.find((r) => r.id === id);
    if (!src) {
        return;
    }
    rows.value.push(newRow({ ...src, id: undefined }));
}

function removeRow(id) {
    rows.value = rows.value.filter((r) => r.id !== id);
}

const nilaiColumns = [
    { key: 'idx', label: '#', align: 'center' },
    { key: 'sumber', label: 'Sumber', wrap: true, maxWidth: '260px' },
    { key: 'totalNilai', label: 'Total Nilai', align: 'right' },
    { key: 'pajak', label: 'Pajak', align: 'center' },
    { key: 'total', label: 'Total', align: 'right' },
    { key: 'hitung', label: 'Hitung', align: 'center' },
    { key: 'x', label: 'X', align: 'center' },
    { key: 'subtotal', label: 'Subtotal', align: 'right' },
];
</script>

<template>
    <AppLayout>
        <PageHeader :title="props.title">
            <template #actions>
                <Button size="sm" @click="soModalOpen = true"><Plus /> Dari SO</Button>
            </template>
        </PageHeader>

        <div class="space-y-4">
            <Card class="p-4">
                <h2 class="mb-3 text-sm font-bold uppercase tracking-wide">Form Manual</h2>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <FormField label="Total Nilai (sebelum pajak)" required>
                        <CurrencyInput v-model="manualForm.totalNilai" placeholder="0" />
                    </FormField>
                    <FormField label="Jumlah Total">
                        <Input v-model="manualForm.jumlahTotal" type="number" min="1" @input="onManualTotal" />
                    </FormField>
                    <FormField label="Jumlah Kirim">
                        <div class="flex items-center gap-2">
                            <Input v-model="manualForm.jumlahKirim" type="number" min="0" :disabled="manualForm.samakan" class="flex-1" />
                            <label class="flex shrink-0 cursor-pointer items-center gap-1 text-xs text-muted-foreground" title="Samakan dengan jumlah total">
                                <input v-model="manualForm.samakan" type="checkbox" class="size-4 accent-primary" @change="onManualTotal" /> Sama
                            </label>
                        </div>
                    </FormField>
                    <FormField label="Pajak (%)">
                        <Input v-model="manualForm.persenPajak" type="number" min="0" max="100" step="0.1" />
                    </FormField>
                </div>
                <div class="mt-3 flex justify-end">
                    <Button size="sm" @click="addManual"><Plus /> Tambah ke Tabel</Button>
                </div>
            </Card>

            <div class="space-y-3">
                <h2 class="text-sm font-bold uppercase tracking-wide">Tabel Nilai ({{ rows.length }} baris)</h2>
                <DataTable
                    :columns="nilaiColumns"
                    :rows="rows"
                    :loading="false"
                    :page="1"
                    :total-pages="1"
                    :total="rows.length"
                    :per-page="100"
                    :per-page-options="[100]"
                    :show-footer="false"
                    empty-title="Belum ada baris"
                    empty-message="Tambahkan lewat form manual atau ambil dari SO."
                >
                    <template #cell-idx="{ row }">{{ rows.indexOf(row) + 1 }}</template>
                    <template #cell-sumber="{ row }">
                        <div class="min-w-0">
                            <span v-if="row.so" class="rounded bg-indigo-100 px-2 py-0.5 text-[11px] font-semibold text-indigo-700">{{ row.so }}<template v-if="row.code"> [{{ row.code }}]</template></span>
                            <span v-else class="rounded bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600">Manual</span>
                            <p v-if="row.name" class="mt-0.5 truncate text-xs text-muted-foreground" :title="row.name">{{ row.name }}</p>
                        </div>
                    </template>
                    <template #cell-totalNilai="{ row }">{{ formatRupiah(parseNumID(row.totalNilai)) }}</template>
                    <template #cell-pajak="{ row }">{{ parseNumID(row.persenPajak) }}%</template>
                    <template #cell-total="{ row }"><strong>{{ formatRupiah(rowTotal(row)) }}</strong></template>
                    <template #cell-hitung="{ row }">
                        <input v-model="row.hitung" type="checkbox" class="size-4 accent-primary" title="Ikutkan dalam total" />
                    </template>
                    <template #cell-x="{ row }">
                        <Input v-model="row.pengali" type="number" min="0" class="mx-auto h-8 w-20 text-center" title="Pengali" />
                    </template>
                    <template #cell-subtotal="{ row }"><strong>{{ formatRupiah(rowSubtotal(row)) }}</strong></template>
                    <template #actions="{ row }">
                        <div class="flex justify-end gap-1">
                            <Button variant="outline" size="sm" title="Duplikat baris" @click="duplicateRow(row.id)"><Copy /></Button>
                            <Button variant="destructive" size="sm" title="Hapus baris" @click="removeRow(row.id)"><Trash2 /></Button>
                        </div>
                    </template>
                </DataTable>

                <Card class="bg-primary p-4 text-primary-foreground">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="font-semibold">Total Keseluruhan</span>
                        <span class="text-2xl font-bold tabular-nums">{{ formatRupiah(grandTotal) }}</span>
                    </div>
                </Card>
            </div>
        </div>

        <AppModal v-model:open="soModalOpen" title="Ambil dari SO" size="2xl" persistent>
            <SoNilaiPicker ref="soPickerRef" save-label="Pilih Item dan Simpan" @save="appendFromSo" />
            <template #footer>
                <Button variant="ghost" @click="soModalOpen = false">Tutup</Button>
            </template>
        </AppModal>
    </AppLayout>
</template>
