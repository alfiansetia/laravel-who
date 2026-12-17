<script setup>
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import { Calendar as CalendarIcon, ChevronLeft, ChevronRight, X } from '@lucide/vue';
import Button from '@/components/ui/Button.vue';

// Pemilih tanggal saja (tanpa jam), pasangan DateTimePicker.
// v-model format `YYYY-MM-DD` + emit `change` tiap aksi user.
const props = defineProps({
    placeholder: { type: String, default: 'Pilih tanggal...' },
    disabled: { type: Boolean, default: false },
    clearable: { type: Boolean, default: true },
});

const model = defineModel({ type: String, default: '' });
const emit = defineEmits(['change']);

const MONTHS = [
    'Januari',
    'Februari',
    'Maret',
    'April',
    'Mei',
    'Juni',
    'Juli',
    'Agustus',
    'September',
    'Oktober',
    'November',
    'Desember',
];
const SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
const DAYS = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];

const pad = (n) => String(n).padStart(2, '0');

const parsed = computed(() => {
    const m = String(model.value ?? '').match(/^(\d{4})-(\d{2})-(\d{2})$/);
    if (!m) {
        return null;
    }
    return { y: +m[1], mo: +m[2], d: +m[3] };
});

const display = computed(() => {
    const p = parsed.value;
    if (!p) {
        return '';
    }
    return `${p.d} ${SHORT[p.mo - 1]} ${p.y}`;
});

const today = new Date();
const view = ref({ y: today.getFullYear(), m: today.getMonth() });
const viewMode = ref('days');

function decadeStart(year) {
    return Math.floor(year / 12) * 12;
}

const yearStart = ref(decadeStart(today.getFullYear()));
const yearRange = computed(() => Array.from({ length: 12 }, (_, i) => yearStart.value + i));

const cells = computed(() => {
    const { y, m } = view.value;
    const offset = (new Date(y, m, 1).getDay() + 6) % 7;
    const dim = new Date(y, m + 1, 0).getDate();
    const prevDim = new Date(y, m, 0).getDate();
    const out = [];
    for (let i = 0; i < 42; i++) {
        const n = i - offset + 1;
        if (n < 1) {
            const d = new Date(y, m - 1, prevDim + n);
            out.push({ y: d.getFullYear(), mo: d.getMonth() + 1, d: d.getDate(), inMonth: false });
        } else if (n > dim) {
            const d = new Date(y, m + 1, n - dim);
            out.push({ y: d.getFullYear(), mo: d.getMonth() + 1, d: d.getDate(), inMonth: false });
        } else {
            out.push({ y, mo: m + 1, d: n, inMonth: true });
        }
    }
    return out;
});

function isSelected(c) {
    const p = parsed.value;
    return !!p && p.y === c.y && p.mo === c.mo && p.d === c.d;
}

function isToday(c) {
    return c.y === today.getFullYear() && c.mo === today.getMonth() + 1 && c.d === today.getDate();
}

function stamp(y, mo, d) {
    return `${y}-${pad(mo)}-${pad(d)}`;
}

function commit(next) {
    model.value = next;
    emit('change', next);
}

function selectDay(c) {
    view.value = { y: c.y, m: c.mo - 1 };
    commit(stamp(c.y, c.mo, c.d));
    open.value = false;
    unbind();
}

function moveMonth(delta) {
    const d = new Date(view.value.y, view.value.m + delta, 1);
    view.value = { y: d.getFullYear(), m: d.getMonth() };
}

function openYears() {
    yearStart.value = decadeStart(view.value.y);
    viewMode.value = 'years';
}

function selectMonth(month) {
    view.value = { ...view.value, m: month };
    viewMode.value = 'days';
}

function selectYear(year) {
    view.value = { ...view.value, y: year };
    viewMode.value = 'days';
}

function moveBack() {
    if (viewMode.value === 'days') {
        moveMonth(-1);
    } else if (viewMode.value === 'months') {
        view.value = { ...view.value, y: view.value.y - 1 };
    } else {
        yearStart.value -= 12;
    }
}

function moveForward() {
    if (viewMode.value === 'days') {
        moveMonth(1);
    } else if (viewMode.value === 'months') {
        view.value = { ...view.value, y: view.value.y + 1 };
    } else {
        yearStart.value += 12;
    }
}

function goToday() {
    const t = new Date();
    view.value = { y: t.getFullYear(), m: t.getMonth() };
    commit(stamp(t.getFullYear(), t.getMonth() + 1, t.getDate()));
    open.value = false;
    unbind();
}

function clear() {
    commit('');
    open.value = false;
}

const open = ref(false);
const triggerEl = ref(null);
const panelEl = ref(null);
const panelStyle = ref({});

function placePanel() {
    const el = triggerEl.value;
    if (!el) {
        return;
    }
    const rect = el.getBoundingClientRect();
    const panelHeight = 340;
    const spaceBelow = window.innerHeight - rect.bottom;
    const above = spaceBelow < panelHeight + 8 && rect.top > panelHeight + 8;
    panelStyle.value = {
        position: 'fixed',
        left: `${Math.max(8, Math.min(rect.left, window.innerWidth - 336))}px`,
        width: '320px',
        zIndex: 200,
        ...(above
            ? { bottom: `${Math.max(8, window.innerHeight - rect.top + 4)}px` }
            : { top: `${rect.bottom + 4}px` }),
    };
}

async function toggle() {
    if (props.disabled) {
        return;
    }
    open.value = !open.value;
    if (open.value) {
        const p = parsed.value;
        view.value = p ? { y: p.y, m: p.mo - 1 } : { y: today.getFullYear(), m: today.getMonth() };
        viewMode.value = 'days';
        await nextTick();
        placePanel();
        bind();
    } else {
        unbind();
    }
}

function onOutside(e) {
    if (!open.value) {
        return;
    }
    const t = e.target;
    if (panelEl.value?.contains(t) || triggerEl.value?.contains(t)) {
        return;
    }
    open.value = false;
    unbind();
}

function onKey(e) {
    if (e.key === 'Escape' && open.value) {
        open.value = false;
        unbind();
    }
}

let bound = false;
function bind() {
    if (bound) {
        return;
    }
    bound = true;
    document.addEventListener('pointerdown', onOutside, true);
    document.addEventListener('keydown', onKey);
}

function unbind() {
    if (!bound) {
        return;
    }
    bound = false;
    document.removeEventListener('pointerdown', onOutside, true);
    document.removeEventListener('keydown', onKey);
}

onBeforeUnmount(unbind);
</script>

<template>
    <div ref="triggerEl">
        <Button
            type="button"
            variant="outline"
            class="w-full justify-start font-normal"
            :disabled="disabled"
            @click="toggle"
        >
            <CalendarIcon class="mr-2 size-4 shrink-0 opacity-60" />
            <span :class="['flex-1 truncate text-left', display ? '' : 'text-muted-foreground']">
                {{ display || placeholder }}
            </span>
            <span
                v-if="clearable && display"
                role="button"
                tabindex="0"
                aria-label="Hapus tanggal"
                class="rounded p-0.5 hover:bg-accent"
                @click.stop="clear"
                @keydown.enter.stop="clear"
            >
                <X class="size-4 opacity-60" />
            </span>
        </Button>
        <Teleport to="body">
            <div
                v-if="open"
                ref="panelEl"
                data-date-panel
                class="rounded-lg border bg-white p-3 shadow-lg"
                :style="panelStyle"
            >
                <div class="mb-2 flex items-center justify-between gap-1">
                    <Button
                        variant="ghost"
                        size="icon"
                        :aria-label="viewMode === 'days' ? 'Bulan lalu' : viewMode === 'months' ? 'Tahun lalu' : '12 tahun sebelumnya'"
                        @click="moveBack"
                    >
                        <ChevronLeft class="size-4" />
                    </Button>
                    <div class="flex min-w-0 items-center justify-center gap-0.5">
                        <template v-if="viewMode === 'days'">
                            <Button
                                variant="ghost"
                                size="sm"
                                class="h-8 px-2 text-sm font-semibold"
                                aria-label="Pilih bulan"
                                @click="viewMode = 'months'"
                            >
                                {{ MONTHS[view.m] }}
                            </Button>
                            <Button
                                variant="ghost"
                                size="sm"
                                class="h-8 px-2 text-sm font-semibold"
                                aria-label="Pilih tahun"
                                @click="openYears"
                            >
                                {{ view.y }}
                            </Button>
                        </template>
                        <Button
                            v-else-if="viewMode === 'months'"
                            variant="ghost"
                            size="sm"
                            class="h-8 px-2 text-sm font-semibold"
                            aria-label="Pilih tahun"
                            @click="openYears"
                        >
                            {{ view.y }}
                        </Button>
                        <p v-else class="px-2 text-sm font-semibold">{{ yearRange[0] }}&ndash;{{ yearRange[11] }}</p>
                    </div>
                    <Button
                        variant="ghost"
                        size="icon"
                        :aria-label="viewMode === 'days' ? 'Bulan depan' : viewMode === 'months' ? 'Tahun depan' : '12 tahun berikutnya'"
                        @click="moveForward"
                    >
                        <ChevronRight class="size-4" />
                    </Button>
                </div>

                <template v-if="viewMode === 'days'">
                    <div class="mb-1 grid grid-cols-7 gap-1 text-center text-[11px] font-medium text-muted-foreground">
                        <span v-for="d in DAYS" :key="d">{{ d }}</span>
                    </div>
                    <div class="grid grid-cols-7 gap-1">
                        <button
                            v-for="(c, i) in cells"
                            :key="i"
                            type="button"
                            class="flex size-8 items-center justify-center rounded-md text-sm transition-colors hover:bg-accent"
                            :class="[
                                isSelected(c) ? 'bg-primary font-semibold text-primary-foreground hover:bg-primary' : '',
                                !isSelected(c) && isToday(c) ? 'ring-1 ring-inset ring-primary' : '',
                                !c.inMonth ? 'opacity-40' : '',
                            ]"
                            @click="selectDay(c)"
                        >
                            {{ c.d }}
                        </button>
                    </div>
                </template>
                <div v-else-if="viewMode === 'months'" class="grid grid-cols-3 gap-1">
                    <button
                        v-for="(name, i) in SHORT"
                        :key="name"
                        type="button"
                        class="rounded-md px-2 py-2 text-sm transition-colors hover:bg-accent"
                        :class="i === view.m ? 'bg-primary font-semibold text-primary-foreground hover:bg-primary' : ''"
                        @click="selectMonth(i)"
                    >
                        {{ name }}
                    </button>
                </div>
                <div v-else class="grid grid-cols-3 gap-1">
                    <button
                        v-for="year in yearRange"
                        :key="year"
                        type="button"
                        class="rounded-md px-2 py-2 text-sm transition-colors hover:bg-accent"
                        :class="year === view.y ? 'bg-primary font-semibold text-primary-foreground hover:bg-primary' : ''"
                        @click="selectYear(year)"
                    >
                        {{ year }}
                    </button>
                </div>
                <div class="mt-2 flex items-center justify-between border-t pt-2">
                    <Button variant="ghost" size="sm" @click="goToday()">Hari ini</Button>
                    <Button variant="outline" size="sm" @click="open = false; unbind()">Tutup</Button>
                </div>
            </div>
        </Teleport>
    </div>
</template>
