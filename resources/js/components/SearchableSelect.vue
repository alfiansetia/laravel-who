<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { Check, ChevronsUpDown } from '@lucide/vue';

const props = defineProps({
    modelValue: { type: [String, Number, null], default: '' },
    options: { type: Array, default: () => [] },
    placeholder: { type: String, default: 'Pilih...' },
    searchPlaceholder: { type: String, default: 'Ketik untuk mencari...' },
    clearable: { type: Boolean, default: true },
    disabled: { type: Boolean, default: false },
    error: { type: String, default: '' },
    labelKey: { type: String, default: 'label' },
    valueKey: { type: String, default: 'value' },
    debounce: { type: Number, default: 300 },
    minLength: { type: Number, default: 1 },
    loading: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue', 'search']);

const open = ref(false);
const keyword = ref('');
const triggerEl = ref(null);
const panelEl = ref(null);
const searchInputEl = ref(null);
const panelStyle = ref({});
let searchTimer = null;

function cancelPendingSearch() {
    if (searchTimer) {
        clearTimeout(searchTimer);
        searchTimer = null;
    }
}

function onSearch(e) {
    keyword.value = e.target.value;
    cancelPendingSearch();
    const val = keyword.value;
    if (val.length > 0 && val.length < props.minLength) {
        return;
    }
    searchTimer = setTimeout(() => {
        searchTimer = null;
        if (!open.value) {
            return;
        }
        emit('search', val);
    }, props.debounce);
}

const filtered = computed(() => {
    const q = keyword.value.trim().toLowerCase();
    if (!q) {
        return props.options;
    }
    return props.options.filter((o) => String(o[props.labelKey] ?? o.label ?? o.name ?? '').toLowerCase().includes(q));
});

const selectedLabel = computed(() => {
    const found = props.options.find((o) => String(o[props.valueKey] ?? o.value ?? o.id) === String(props.modelValue));
    return found ? (found[props.labelKey] ?? found.label ?? found.name) : '';
});

function placePanel() {
    const el = triggerEl.value;
    if (!el) {
        return;
    }
    const rect = el.getBoundingClientRect();
    const panelHeight = 240;
    const margin = 8;
    // Panel selebar trigger, tapi tidak boleh keluar viewport
    // (teks option panjang tidak boleh mendorong panel ke kanan).
    const width = Math.max(0, Math.min(rect.width, window.innerWidth - margin * 2));
    const left = Math.max(margin, Math.min(rect.left, window.innerWidth - width - margin));
    const spaceBelow = window.innerHeight - rect.bottom;
    const above = spaceBelow < panelHeight + 8 && rect.top > panelHeight + 8;
    panelStyle.value = {
        position: 'fixed',
        left: `${left}px`,
        width: `${width}px`,
        zIndex: 200,
        ...(above
            ? { bottom: `${Math.max(8, window.innerHeight - rect.top + 4)}px`, maxHeight: `${Math.min(panelHeight, rect.top - 16)}px` }
            : { top: `${rect.bottom + 4}px`, maxHeight: `${Math.min(panelHeight, spaceBelow - 8)}px` }),
    };
}

async function toggle() {
    if (props.disabled) {
        return;
    }
    open.value = !open.value;
    if (open.value) {
        await nextTick();
        placePanel();
        searchInputEl.value?.focus?.({ preventScroll: true });
    }
}

function onOutside(e) {
    if (!open.value) {
        return;
    }
    const t = triggerEl.value;
    const p = panelEl.value;
    if (t?.contains(e.target) || p?.contains(e.target)) {
        return;
    }
    open.value = false;
}

function onKey(e) {
    if (e.key === 'Escape' && open.value) {
        open.value = false;
    }
}

function onViewport() {
    if (open.value) {
        placePanel();
    }
}

function choose(opt) {
    cancelPendingSearch();
    emit('update:modelValue', opt[props.valueKey] ?? opt.value ?? opt.id);
    open.value = false;
    keyword.value = '';
}

function clearSelection() {
    cancelPendingSearch();
    emit('update:modelValue', '');
    open.value = false;
    keyword.value = '';
}

watch(open, (v) => {
    if (!v) {
        cancelPendingSearch();
        keyword.value = '';
        return;
    }
    document.addEventListener('pointerdown', onOutside, true);
    window.addEventListener('resize', onViewport);
    window.addEventListener('scroll', onViewport, true);
});

watch(
    () => open.value,
    (v, prev) => {
        if (prev && !v) {
            document.removeEventListener('pointerdown', onOutside, true);
            window.removeEventListener('resize', onViewport);
            window.removeEventListener('scroll', onViewport, true);
        }
    },
);

onBeforeUnmount(() => {
    cancelPendingSearch();
    document.removeEventListener('pointerdown', onOutside, true);
    window.removeEventListener('resize', onViewport);
    window.removeEventListener('scroll', onViewport, true);
});
</script>

<template>
    <div class="min-w-0">
        <button
            ref="triggerEl"
            type="button"
            data-searchable-select-trigger
            :disabled="disabled"
            class="flex h-9 w-full items-center justify-between gap-2 rounded-md border border-input bg-background px-3 text-sm shadow-sm disabled:opacity-50"
            @click="toggle"
        >
            <span class="min-w-0 flex-1 truncate text-left" :class="selectedLabel ? '' : 'text-muted-foreground'" :title="selectedLabel || placeholder">{{ selectedLabel || placeholder }}</span>
            <ChevronsUpDown class="size-4 shrink-0 text-muted-foreground" />
        </button>
        <Teleport to="body">
            <div
                v-if="open"
                ref="panelEl"
                data-searchable-select-panel
                class="pointer-events-auto overflow-y-auto rounded-md border bg-white p-1 shadow-lg"
                :style="panelStyle"
            >
                <input
                    ref="searchInputEl"
                    :placeholder="searchPlaceholder"
                    class="mb-1 h-8 w-full rounded border px-2 text-base md:text-sm"
                    @input="onSearch"
                />
                <div v-if="loading" class="px-1 py-1">
                    <div v-for="n in 3" :key="n" class="mb-1 h-8 animate-pulse rounded bg-slate-100" />
                </div>
                <div v-else class="max-h-48 overflow-y-auto">
                    <button
                        v-if="clearable && modelValue !== ''"
                        type="button"
                        class="w-full rounded px-2 py-1.5 text-left text-xs text-muted-foreground hover:bg-accent"
                        @click="clearSelection"
                    >
                        Hapus pilihan
                    </button>
                    <button
                        v-for="opt in filtered"
                        :key="String(opt[valueKey] ?? opt.value ?? opt.id)"
                        type="button"
                        class="flex w-full items-center justify-between rounded px-2 py-1.5 text-left text-sm hover:bg-accent"
                        @click="choose(opt)"
                    >
                        <span class="min-w-0 flex-1 truncate" :title="opt[labelKey] ?? opt.label ?? opt.name">{{ opt[labelKey] ?? opt.label ?? opt.name }}</span>
                        <Check v-if="String(opt[valueKey] ?? opt.value ?? opt.id) === String(modelValue)" class="size-4 shrink-0" />
                    </button>
                    <p v-if="filtered.length === 0" class="px-2 py-3 text-center text-xs text-muted-foreground">Data tidak ditemukan.</p>
                </div>
            </div>
        </Teleport>
        <p v-if="error" class="mt-1 text-xs text-destructive">{{ error }}</p>
    </div>
</template>
