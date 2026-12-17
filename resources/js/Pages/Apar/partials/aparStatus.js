// Helper status APAR bersama untuk tabel dan grouping per area.
// expiredState: 'expired' bila tanggal expired sudah lewat,
//               'soon' bila kurang dari 3 bulan lagi, selain itu ''.

export function expiredState(value) {
    if (!value) {
        return '';
    }
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const exp = new Date(`${value}T00:00:00`);
    if (Number.isNaN(exp.getTime())) {
        return '';
    }
    if (exp < today) {
        return 'expired';
    }
    const limit = new Date(today);
    limit.setMonth(limit.getMonth() + 3);
    return exp < limit ? 'soon' : '';
}

export function expiredClass(value) {
    const state = expiredState(value);
    if (state === 'expired') {
        return 'font-semibold text-red-600';
    }
    return state === 'soon' ? 'font-semibold text-amber-600' : '';
}

// Kelipatan 12 bulan penuh ditulis tahun (12 -> 1 Tahun); selain itu tetap
// bulan (18 -> 18 Bulan, bukan 1,5 Tahun).
export function formatMasa(months) {
    const m = Number(months ?? 0);
    if (m > 0 && m % 12 === 0) {
        return `${m / 12} Tahun`;
    }
    return `${m} Bulan`;
}
