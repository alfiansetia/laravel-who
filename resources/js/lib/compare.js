// Logika murni untuk Banding Tabel (tanpa Vue) — dipakai Pages/CompareList,
// bisa dites langsung via node.
export function normalizeKey(value, opts = {}) {
    const { ignoreCase = true, trim = true } = opts;
    let s = value === null || value === undefined ? '' : String(value);
    if (trim) {
        s = s.trim().replace(/\s+/g, ' ');
    }
    if (ignoreCase) {
        s = s.toLowerCase();
    }
    return s;
}

export function displayValue(v) {
    if (v === null || v === undefined) {
        return '';
    }
    if (v instanceof Date) {
        return v.toLocaleDateString('id-ID');
    }
    return String(v);
}

export function detectDelimiter(sampleLines) {
    const candidates = ['\t', ';', ',', '|'];
    let best = '\t';
    let bestScore = -1;
    for (const d of candidates) {
        let score = 0;
        for (const line of sampleLines) {
            score += line.split(d).length - 1;
        }
        if (score > bestScore) {
            bestScore = score;
            best = d;
        }
    }
    return best;
}

// Pecah teks CSV/TSV (tab, titik-koma, koma, pipa) + dukung kutip ganda.
// Baris pertama dianggap header oleh pemanggil.
export function parseDelimited(text) {
    const clean = String(text ?? '').replace(/\r/g, '');
    const lines = clean.split('\n').filter((l) => l.trim() !== '');
    if (lines.length === 0) {
        return [];
    }
    const delim = detectDelimiter(lines.slice(0, 5));
    const out = [];
    for (const line of lines) {
        const cells = [];
        let cur = '';
        let inQuote = false;
        for (let i = 0; i < line.length; i++) {
            const ch = line[i];
            if (ch === '"') {
                if (inQuote && line[i + 1] === '"') {
                    cur += '"';
                    i++;
                } else {
                    inQuote = !inQuote;
                }
            } else if (ch === delim && !inQuote) {
                cells.push(cur.trim());
                cur = '';
            } else {
                cur += ch;
            }
        }
        cells.push(cur.trim());
        if (cells.some((c) => String(c).trim() !== '')) {
            out.push(cells.map((c) => (c === '' ? null : c)));
        }
    }
    return out;
}

// Ubah matriks (baris pertama = header) jadi { headers, rows, skipped }.
// Header kosong jadi "Kolom N", header ganda diberi suffix (2).
export function matrixToTable(matrix) {
    if (!matrix || matrix.length === 0) {
        return { headers: [], rows: [], skipped: 0 };
    }
    const rawHeader = matrix[0].map((h, i) => {
        const t = displayValue(h).trim();
        return t !== '' ? t : `Kolom ${i + 1}`;
    });
    const seen = new Set();
    const headers = rawHeader.map((h) => {
        let name = h;
        let n = 2;
        while (seen.has(name)) {
            name = `${h} (${n})`;
            n++;
        }
        seen.add(name);
        return name;
    });
    const rows = [];
    let skipped = 0;
    for (let r = 1; r < matrix.length; r++) {
        const line = matrix[r];
        const obj = {};
        let empty = true;
        headers.forEach((h, c) => {
            const v = line[c] === undefined ? null : line[c];
            obj[h] = v instanceof Date ? v.toLocaleDateString('id-ID') : (v ?? '');
            if (String(displayValue(v)).trim() !== '') {
                empty = false;
            }
        });
        if (empty) {
            skipped++;
            continue;
        }
        rows.push(obj);
    }
    return { headers, rows, skipped };
}

export function summarizeRow(row, headers, keyCol) {
    if (!row) {
        return '-';
    }
    const parts = headers
        .filter((h) => h !== keyCol)
        .slice(0, 3)
        .map((h) => String(row[h] ?? '').trim())
        .filter(Boolean);
    return parts.length > 0 ? parts.join(' | ') : '-';
}

// Bandingkan dua daftar berdasar kolom kunci.
// status: 'sama' | 'hanya_a' | 'hanya_b'. Urut A-Z berdasar kunci tampil.
export function buildCompare({ rowsA, keyA, headersA, rowsB, keyB, headersB, ignoreCase = true, trimSpace = true }) {
    const opts = { ignoreCase, trim: trimSpace };
    const mapA = new Map();
    const mapB = new Map();
    for (const row of rowsA) {
        const k = normalizeKey(row[keyA], opts);
        if (k === '') {
            continue;
        }
        if (!mapA.has(k)) {
            mapA.set(k, row);
        }
    }
    for (const row of rowsB) {
        const k = normalizeKey(row[keyB], opts);
        if (k === '') {
            continue;
        }
        if (!mapB.has(k)) {
            mapB.set(k, row);
        }
    }
    const out = [];
    for (const [k, rowA] of mapA) {
        const rowB = mapB.get(k);
        out.push({
            kunci: String(rowA[keyA] ?? '').trim(),
            status: rowB ? 'sama' : 'hanya_a',
            detailA: summarizeRow(rowA, headersA, keyA),
            detailB: summarizeRow(rowB, headersB, keyB),
            _sort: k,
        });
    }
    for (const [k, rowB] of mapB) {
        if (mapA.has(k)) {
            continue;
        }
        out.push({
            kunci: String(rowB[keyB] ?? '').trim(),
            status: 'hanya_b',
            detailA: '-',
            detailB: summarizeRow(rowB, headersB, keyB),
            _sort: k,
        });
    }
    out.sort((a, b) => String(a._sort).localeCompare(String(b._sort), 'id-ID', { numeric: true }));
    return out.map(({ _sort, ...rest }) => rest);
}

export function countDuplicates(rows, keyCol, opts = {}) {
    const keys = rows.map((row) => normalizeKey(row[keyCol], opts)).filter((k) => k !== '');
    return keys.length - new Set(keys).size;
}
