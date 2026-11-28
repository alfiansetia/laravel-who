/** Helper packing list — replika JS dari `PackItem::flattenedFor()` (max 2 level).
 * Aturan: top dengan show_number=true dapat 1,2,3...; anak dari induk
 * bernomor dapat a,b,c...; anak dari induk tanpa nomor restart 1,2,3.
 * Dipakai tabel detail product/PL, preview form PL, dan ambil PL di form QC.
 */

/** 0->a, 25->z, 26->aa. */
export function packAlpha(idx) {
    let n = idx;
    let s = '';
    do {
        s = String.fromCharCode(97 + (n % 26)) + s;
        n = Math.floor(n / 26) - 1;
    } while (n >= 0);
    return s;
}

/**
 * Ratakan items pack (flat `parent_id` maupun nested `children`/`items`)
 * jadi baris urut `{ item, qty, is_group, level, display_no }`.
 * @param {object|Array} packOrItems pack (`{ items }`) atau array items
 */
export function flattenPackRows(packOrItems) {
    const raw = Array.isArray(packOrItems) ? packOrItems : (packOrItems?.items ?? []);
    if (!raw.length) {
        return [];
    }
    const sorted = [...raw].sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0) || (a.id ?? 0) - (b.id ?? 0));
    let tops = sorted.filter((it) => !it.parent_id);
    if (!tops.length) {
        tops = sorted;
    }
    const out = [];
    let topCounter = 1;
    for (const top of tops) {
        const topShow = top.show_number ?? true;
        const topNo = topShow ? String(topCounter++) : '';
        out.push({
            item: top.item ?? '-',
            qty: top.qty ?? '',
            is_group: !!top.is_group,
            level: 0,
            display_no: topNo,
        });
        const linked = sorted.filter((c) => c.parent_id === top.id);
        const nested = [...(top.children ?? []), ...(top.items ?? [])];
        const seen = new Set(linked.map((c) => c.id));
        for (const n of nested) {
            if (n?.id == null || seen.has(n.id)) {
                continue;
            }
            seen.add(n.id);
            linked.push(n);
        }
        linked.sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0) || (a.id ?? 0) - (b.id ?? 0));
        if (!linked.length) {
            continue;
        }
        if (topShow) {
            linked.forEach((child, ci) => {
                const show = child.show_number ?? true;
                out.push({
                    item: child.item ?? '-',
                    qty: child.qty ?? '',
                    is_group: !!child.is_group,
                    level: 1,
                    display_no: show ? packAlpha(ci) : '',
                });
            });
        } else {
            let cc = 1;
            for (const child of linked) {
                const show = child.show_number ?? true;
                out.push({
                    item: child.item ?? '-',
                    qty: child.qty ?? '',
                    is_group: !!child.is_group,
                    level: 1,
                    display_no: show ? String(cc++) : '',
                });
            }
        }
    }
    return out;
}
