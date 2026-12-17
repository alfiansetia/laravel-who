<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Apar extends Model
{
    protected $fillable = [
        'area',
        'jadwal',
        'masa',
        'isi',
        'jenis',
        'desc',
    ];

    protected $casts = [
        'jadwal' => 'date:Y-m-d',
        'masa' => 'integer',
        'isi' => 'integer',
    ];

    protected $appends = ['expired', 'lokasi'];

    /**
     * Label lokasi untuk form cetak: "{area} ({jenis})",
     * jenis kosong/null cukup area saja (cth: "C01 (CO2)" / "C01").
     */
    public function getLokasiAttribute(): string
    {
        $jenis = trim((string) ($this->jenis ?? ''));

        return $jenis !== ''
            ? $this->area.' ('.$jenis.')'
            : (string) $this->area;
    }

    public function getExpiredAttribute(): ?string
    {
        if (! $this->jadwal) {
            return null;
        }

        // masa dalam bulan (sejak migrasi convert_apars_masa_years_to_months).
        return $this->jadwal->copy()->addMonthsNoOverflow((int) ($this->masa ?? 0))->format('Y-m-d');
    }
}
