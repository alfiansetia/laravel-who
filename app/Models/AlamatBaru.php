<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AlamatBaru extends Model
{
    protected $guarded = ['id'];

    public function kolis()
    {
        return $this->hasMany(Koli::class);
    }

    /**
     * Pecah field `do` gabungan jadi daftar nomor DO.
     * Contoh: "CENT/OUT/18062 & CENT/OUT/18059" → ["CENT/OUT/18062", "CENT/OUT/18059"].
     * Catatan dalam kurung dibuang: "CENT/OUT/17619(EP-...)" → "CENT/OUT/17619".
     * Pemisah `&`, `,`, `;`, dan baris baru didukung, duplikat (case-insensitive) dibuang.
     * Hanya pola DO yang diambil: "cent/out/18097 (no PO)" → "cent/out/18097".
     *
     * @return string[]
     */
    public static function parseDoNumbers(?string $do): array
    {
        $text = (string) ($do ?? '');
        $text = (string) preg_replace('/\([^()]*\)/', '', $text);
        if (trim($text) === '') {
            return [];
        }

        // Ambil hanya pola DO seperti CENT/OUT/18097 (case-insensitive).
        // Ini menangani "cent/out/18097 (no PO)" atau "cent/out/18097 no PO".
        if (preg_match_all('/[A-Z]+\/OUT\/\d+/i', $text, $matches) && ! empty($matches[0])) {
            $parts = $matches[0];
        } else {
            $parts = preg_split('/[&,;\r\n]+/', $text) ?: [];
        }

        $out = [];
        foreach ($parts as $part) {
            $part = (string) preg_replace('/\s+/', ' ', trim((string) $part));
            if ($part === '') {
                continue;
            }
            $key = strtolower($part);
            if (! array_key_exists($key, $out)) {
                $out[$key] = $part;
            }
        }

        return array_values($out);
    }
}
