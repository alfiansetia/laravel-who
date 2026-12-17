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

    protected $appends = ['expired'];

    public function getExpiredAttribute(): ?string
    {
        if (! $this->jadwal) {
            return null;
        }

        // masa dalam bulan (sejak migrasi convert_apars_masa_years_to_months).
        return $this->jadwal->copy()->addMonthsNoOverflow((int) ($this->masa ?? 0))->format('Y-m-d');
    }
}
