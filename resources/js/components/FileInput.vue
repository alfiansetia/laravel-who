<script setup>
import { computed, ref } from 'vue';
import { Upload, X } from '@lucide/vue';
import { useToast } from '@/composables/useToast';
import { formatFileSize } from '@/lib/format';

// Input file tunggal bergaya dropzone (ekstrak pola Pages/Akl/Form.vue):
// tarik-&-letakkan atau klik untuk pilih, validasi tipe (accept) + ukuran
// (maxSize), file terpilih tampil sebagai chip nama + ukuran + tombol hapus.
// v-model: File | null.
const props = defineProps({
    accept: { type: String, default: '' },
    acceptLabel: { type: String, default: '' },
    maxSize: { type: Number, default: 20 * 1024 * 1024 },
    disabled: { type: Boolean, default: false },
});

const model = defineModel({ default: null });
const toast = useToast();
const fileInput = ref(null);
const dragDepth = ref(0);
const dragging = computed(() => dragDepth.value > 0);

const hint = computed(() => {
    const parts = [];
    if (props.acceptLabel) {
        parts.push(props.acceptLabel);
    }
    if (props.maxSize > 0) {
        parts.push(`maks ${formatFileSize(props.maxSize)}`);
    }
    return parts.join(' • ');
});

function isAccepted(file) {
    const tokens = props.accept.split(',').map((t) => t.trim().toLowerCase()).filter(Boolean);
    if (tokens.length === 0) {
        return true;
    }
    const ext = `.${(file.name.split('.').pop() ?? '').toLowerCase()}`;
    return tokens.some((token) => {
        if (token.startsWith('.')) {
            return ext === token;
        }
        if (token.endsWith('/*')) {
            return (file.type ?? '').startsWith(token.slice(0, -1));
        }
        return (file.type ?? '').toLowerCase() === token;
    });
}

function setFile(file) {
    if (!file || props.disabled) {
        return;
    }
    if (!isAccepted(file)) {
        toast.warning(props.acceptLabel ? `Tipe file tidak didukung (${props.acceptLabel}).` : 'Tipe file tidak didukung.');
        return;
    }
    if (props.maxSize > 0 && file.size > props.maxSize) {
        toast.warning(`Ukuran file maksimal ${formatFileSize(props.maxSize)}.`);
        return;
    }
    model.value = file;
}

function clearFile() {
    model.value = null;
    if (fileInput.value) {
        fileInput.value.value = '';
    }
}

function openPicker() {
    if (!props.disabled) {
        fileInput.value?.click();
    }
}

function onFilePicked(e) {
    setFile(e.target.files?.[0]);
    e.target.value = '';
}

function onDrop(e) {
    dragDepth.value = 0;
    setFile(e.dataTransfer?.files?.[0]);
}

function onKeydown(e) {
    if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        openPicker();
    }
}
</script>

<template>
    <div>
        <div v-if="model" class="flex items-center justify-between gap-2 rounded-md border bg-slate-50 px-2 py-1.5 text-xs">
            <span class="min-w-0 truncate font-medium">{{ model.name }} <span class="text-muted-foreground">({{ formatFileSize(model.size) }})</span></span>
            <button type="button" title="Hapus file" class="shrink-0 rounded p-1 text-muted-foreground hover:bg-accent hover:text-accent-foreground" @click="clearFile"><X class="size-3.5" /></button>
        </div>
        <div
            v-else
            role="button"
            tabindex="0"
            class="flex min-h-32 cursor-pointer flex-col items-center justify-center gap-1 rounded-lg border-2 border-dashed p-6 text-center transition-colors"
            :class="[
                dragging ? 'border-primary bg-primary/5' : 'border-input hover:border-primary',
                disabled ? 'pointer-events-none opacity-50' : '',
            ]"
            @click="openPicker"
            @keydown="onKeydown"
            @dragenter.prevent="dragDepth++"
            @dragover.prevent
            @dragleave.prevent="dragDepth = Math.max(0, dragDepth - 1)"
            @drop.prevent="onDrop"
        >
            <Upload class="size-6 text-muted-foreground" />
            <p class="text-sm font-medium">Tarik &amp; letakkan file di sini, atau <span class="text-primary underline">klik untuk pilih</span></p>
            <p v-if="hint" class="text-xs text-muted-foreground">{{ hint }}</p>
        </div>
        <input ref="fileInput" type="file" :accept="accept" :disabled="disabled" class="hidden" @change="onFilePicked" />
    </div>
</template>
