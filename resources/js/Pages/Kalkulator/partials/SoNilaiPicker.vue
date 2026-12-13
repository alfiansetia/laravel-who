<script setup>
import { computed, ref } from 'vue';
import DataTable from '@/components/DataTable.vue';
import FormField from '@/components/FormField.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import { useClientTable } from '@/composables/useClientTable';
import { useToast } from '@/composables/useToast';
import api from '@/lib/axios';
import { parseNumID } from '@/lib/format';
import { odooName } from '@/lib/odoo';

const props = defineProps({
    saveLabel: { type: String, default: 'Simpan ke Nilai' },
});

const emit = defineEmits(['save']);

const toast = useToast();

const soOptions = ref([]);
const soLoading = ref(false);
const selectedSoId = ref('');
const soMeta = ref(null);
const pajak = ref(11);
const selected = ref([]);

const itemTable = useClientTable(null, {
    perPage: 50,
    searchKeys: ['code', 'name', 'origin'],
});

const itemSearchBox = ref('');

function onItemSearchInput(e) {
    itemSearchBox.value = e.target.value;
    itemTable.setSearch(e.target.value, 300);
}

function formatRupiah(angka) {
    return `Rp ${Math.round(angka).toLocaleString('id-ID', { maximumFractionDigits: 0 })}`;
}

function lineTotal(line) {
    const subtotal = parseNumID(line.price_subtotal);
    const qtyOrder = parseNumID(line.qty_order, 1) || 1;
    const kirim = parseNumID(line.kirim);
    const pjk = parseNumID(pajak.value);
    return ((subtotal / qtyOrder) * kirim * (1 + pjk / 100)) || 0;
}

const totalPicked = computed(() => {
    const picked = new Set(selected.value.map(String));
    return itemTable.allRows.value
        .filter((r) => picked.size === 0 || picked.has(String(r.key)))
        .reduce((sum, r) => sum + lineTotal(r), 0);
});

function refLabel(item) {
    const customer = odooName(item.partner_id).substring(0, 30);
    return `${item.name ?? ''} - ${customer}`;
}

async function searchSo(kw) {
    if (!kw || String(kw).length < 1) {
        return;
    }
    soLoading.value = true;
    try {
        const res = await api.get('/so', { params: { search: kw, per_page: 10 }, silent: true });
        const body = res.data ?? {};
        const list = Array.isArray(body.data) ? body.data : [];
        soOptions.value = list.map((d) => ({ label: refLabel(d), value: String(d.id) }));
    } catch {
        soOptions.value = [];
    } finally {
        soLoading.value = false;
    }
}

async function pickSo(val) {
    selectedSoId.value = val;
    soMeta.value = null;
    itemTable.setRows([]);
    selected.value = [];
    if (!val) {
        return;
    }
    try {
        const res = await api.get(`/so/${val}`, { block: true, silent: true });
        const body = res.data?.data ?? res.data;
        soMeta.value = body;
        const lines = (body.order_line_detail ?? [])
            // Odoo: baris produk normal punya display_type = false;
            // hanya baris section/note yang dibuang.
            .filter((l) => !['line_section', 'line_note'].includes(String(l.display_type ?? '').trim()))
            .filter((l) => l.default_code || Number(l.product_uom_qty ?? 0) > 0)
            .map((l, i) => {
                const qty = Number(l.product_uom_qty ?? 0) || 0;
                return {
                    key: String(l.id ?? `so-${val}-${i}`),
                    code: l.default_code ?? '-',
                    name: l.name ?? '-',
                    origin: odooName(l.product_id),
                    price_subtotal: Number(l.price_subtotal ?? 0),
                    qty_order: qty,
                    kirim: qty,
                };
            });
        itemTable.setRows(lines);
        selected.value = lines.map((l) => String(l.key));
        if (lines.length === 0) {
            toast.info('SO tidak memiliki item order.');
        }
    } catch (e) {
        toast.error(e.response?.data?.message ?? 'Gagal memuat detail SO.');
    }
}

function onSave() {
    const picked = new Set(selected.value.map(String));
    const rows = itemTable.allRows.value.filter((r) => picked.size === 0 || picked.has(String(r.key)));
    if (rows.length === 0) {
        toast.warning('Pilih minimal satu item untuk disimpan.');
        return;
    }
    const soName = soMeta.value?.name ?? '';
    emit('save', rows.map((r) => ({
        code: r.code ?? '',
        name: r.name ?? '',
        totalNilai: Number(r.price_subtotal ?? 0),
        jumlahTotal: Number(r.qty_order ?? 0) || 1,
        jumlahKirim: parseNumID(r.kirim),
        persenPajak: parseNumID(pajak.value),
        so: soName,
    })));
}

function resetPicker() {
    selectedSoId.value = '';
    soMeta.value = null;
    itemTable.setRows([]);
    selected.value = [];
    itemSearchBox.value = '';
    itemTable.setSearch('', 0);
}

const columns = [
    { key: 'code', label: 'Kode', mono: true },
    { key: 'name', label: 'Deskripsi', wrap: true, maxWidth: '260px' },
    { key: 'price_subtotal', label: 'Subtotal', align: 'right' },
    { key: 'qty_order', label: 'Qty SO', align: 'center' },
    { key: 'kirim', label: 'Kirim', align: 'center' },
    { key: 'total', label: 'Total', align: 'right' },
];

defineExpose({ resetPicker });
</script>

<template>
    <div class="space-y-3">
        <div class="grid gap-3 sm:grid-cols-2">
            <FormField label="Cari Nomor SO">
                <SearchableSelect
                    :model-value="selectedSoId"
                    :options="soOptions"
                    :loading="soLoading"
                    placeholder="Ketik nomor SO..."
                    @update:model-value="pickSo"
                    @search="searchSo"
                />
            </FormField>
            <FormField label="Pajak (%)">
                <Input v-model="pajak" type="number" min="0" max="100" step="0.1" />
            </FormField>
        </div>

        <p v-if="soMeta" class="text-xs text-muted-foreground">
            {{ soMeta.name ?? '' }} - {{ odooName(soMeta.partner_id) }}
        </p>

        <div v-if="itemTable.allRows.value.length > 0" class="flex flex-wrap items-center gap-2">
            <Input :model-value="itemSearchBox" type="search" placeholder="Cari kode / deskripsi..." class="max-w-xs" @input="onItemSearchInput" />
            <span class="ml-auto text-sm font-semibold">Dipilih: {{ formatRupiah(totalPicked) }}</span>
        </div>

        <DataTable
            :columns="columns"
            :rows="itemTable.rows.value"
            :loading="itemTable.loading.value"
            :error="itemTable.error.value"
            :page="itemTable.page.value"
            :total-pages="itemTable.totalPages.value"
            :total="itemTable.total.value"
            :per-page="itemTable.perPage.value"
            :selected="selected"
            row-key="key"
            selectable
            empty-title="Belum ada item SO"
            empty-message="Cari dan pilih nomor SO untuk menampilkan itemnya."
            @update:page="itemTable.setPage"
            @update:per-page="itemTable.setPerPage"
            @update:selected="selected = $event"
            @sort="itemTable.toggleSort"
        >
            <template #cell-code="{ row }">{{ row.code ?? '-' }}</template>
            <template #cell-name="{ row }">{{ row.name ?? '-' }}</template>
            <template #cell-price_subtotal="{ row }">{{ formatRupiah(row.price_subtotal) }}</template>
            <template #cell-qty_order="{ row }">{{ row.qty_order ?? 0 }}</template>
            <template #cell-kirim="{ row }">
                <div @click.stop>
                    <Input v-model="row.kirim" type="number" min="0" class="mx-auto h-8 w-24 text-center" />
                </div>
            </template>
            <template #cell-total="{ row }">{{ formatRupiah(lineTotal(row)) }}</template>
        </DataTable>

        <div class="flex justify-end gap-2">
            <Button variant="ghost" size="sm" @click="resetPicker">Reset</Button>
            <Button size="sm" :disabled="itemTable.allRows.value.length === 0" @click="onSave">{{ props.saveLabel }}</Button>
        </div>
    </div>
</template>
