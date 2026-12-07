/**
 * Expand `urutan` koli jadi daftar nomor karton fisik.
 * Cerminan PHP `parseNumberList()` di app/Helpers/helpers.php.
 *
 * Format didukung: angka (1), range (1-7), koma (1,3,5),
 * campuran (1-3, 5, 7-9), pemisah koma / spasi / titik-koma.
 * Contoh: "1-3" → [1,2,3]; "1,3" → [1,3]; "1-3 5" → [1,2,3,5].
 */
export function expandKoliUrutan(raw) {
    const out = [];
    // Normalisasi "2 - 4" → "2-4" dulu agar spasi di sekitar strip
    // tidak dianggap pemisah.
    const normalized = String(raw ?? '').replace(/\s*-\s*/g, '-');
    const parts = normalized
        .split(/[,\s;]+/)
        .map((s) => s.trim())
        .filter(Boolean);
    for (const p of parts) {
        const m = p.match(/^(\d+)\s*-\s*(\d+)$/);
        if (m) {
            const start = parseInt(m[1], 10);
            const end = parseInt(m[2], 10);
            if (!Number.isFinite(start) || !Number.isFinite(end) || start > end) {
                continue;
            }
            // Guard agar range liar (mis. 1-999999) tidak freeze browser.
            if (end - start > 5000) {
                continue;
            }
            for (let i = start; i <= end; i++) {
                out.push(i);
            }
            continue;
        }
        if (/^\d+$/.test(p)) {
            out.push(parseInt(p, 10));
        }
    }
    return out;
}

export function countKoliUrutan(raw) {
    return expandKoliUrutan(raw).length;
}

/** Validasi longgar untuk input urutan (dipakai bila perlu di client). */
export function isValidKoliUrutan(raw) {
    const s = String(raw ?? '').trim();
    if (!s) {
        return false;
    }
    if (!/^\s*\d+\s*(-\s*\d+\s*)?(\s*[,;\s]\s*\d+\s*(-\s*\d+\s*)?)*$/.test(s)) {
        return false;
    }
    for (const n of expandKoliUrutan(s)) {
        if (n <= 0) {
            return false;
        }
    }
    return expandKoliUrutan(s).length > 0;
}
