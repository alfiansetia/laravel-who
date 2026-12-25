<?php

namespace App\Services;

use App\Models\Product;
use App\Services\Odoo\OdooClient;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

class StockServices
{
    private const QUANT_FIELDS = [
        'product_id', 'location_id', 'lot_id', 'itds_expired',
        'package_id', 'owner_id', 'reserved_quantity', 'quantity',
        'product_uom_id', 'write_date', 'company_id',
    ];

    public function __construct(private OdooClient $odoo) {}

    public function getAll(array|string|null $locations = [])
    {
        $locations = self::normalizeLocations($locations);

        $result = $this->odoo->readGroup(
            'stock.quant',
            self::internalDomain($locations),
            self::QUANT_FIELDS,
            ['product_id', 'location_id'],
            ['lazy' => true],
            [
                'tz' => 'GMT',
                'active_model' => 'stock.quantity.history',
                'active_id' => 1106,
                'active_ids' => [1106],
                'search_default_internal_loc' => 1,
                'group_by' => ['product_id', 'location_id'],
                'search_disable_custom_filters' => true,
            ],
        );

        $data = collect($result ?? []);

        // 1. Ekstrak info dasar dan kumpulkan semua 'code' unik
        $mappedData = $data->map(function ($item) {
            [$id, $code, $name] = pecah_code($item['product_id']);

            return [
                'id' => $id,
                'quantity' => $item['quantity'] ?? 0,
                'code' => $code,
                'name' => $name,
                'original' => $item,
            ];
        });

        // 2. Query database hanya untuk kode yang ada di data (Map untuk O(1) lookup)
        $productMap = Product::whereIn('code', $mappedData->pluck('code')->unique()->filter())
            ->pluck('akl', 'code');

        // 3. Masukkan 'akl' ke hasil akhir
        return $mappedData->map(function ($item) use ($productMap) {
            $item['akl'] = $productMap[$item['code']] ?? null;

            return $item;
        });
    }

    public function lot(int $id, array|string|null $locations = [], int $limit = 10)
    {
        $locations = self::normalizeLocations($locations);

        $result = $this->odoo->searchRead('stock.quant', array_merge(
            [['product_id', 'in', [$id]]],
            self::locationOr([], $locations),
        ), self::QUANT_FIELDS, $limit, 0, '', [
            'active_model' => 'product.template',
            'active_id' => 21418,
            'active_ids' => [21418],
            'search_default_internal_loc' => 1,
            'search_disable_custom_filters' => true,
        ]);

        $data = collect(Arr::get($result, 'records', []) ?? []);

        return $data->map(fn ($item) => static::mapQuantRow($item));
    }

    /**
     * Ambil semua lot/quant untuk lokasi sekaligus (bulk, paginasi).
     *
     * Pengganti N+1 query lot($id) per produk untuk kebutuhan opname lot:
     * 1 request search_read per halaman per lokasi, lalu agregat
     * quantity per (produk, lot, expired) di PHP.
     *
     * Bila $expiryCutoff (datetime string) diisi, filter
     * `itds_expired <= cutoff` dikirim ke domain Odoo agar baris yang
     * kembali jauh lebih sedikit; pemanggil tetap wajib menyaring ulang
     * per tanggal lokal karena nilai tersimpan dalam UTC. Bila cutoff
     * kosong dan $onlyWithExpiry true, hanya filter
     * `itds_expired != false` yang dikirim (semua ED, tanpa batas atas).
     */
    public function lotBulk(array|string|null $locations = [], int $batchSize = 2000, ?string $expiryCutoff = null, bool $onlyWithExpiry = false)
    {
        $locations = self::normalizeLocations($locations);
        $domain = array_merge(
            [['location_id.usage', '=', 'internal']],
            self::locationOr([], $locations),
            [['quantity', '>', 0]],
        );

        if ($expiryCutoff !== null && $expiryCutoff !== '') {
            $domain[] = ['itds_expired', '!=', false];
            $domain[] = ['itds_expired', '<=', $expiryCutoff];
        } elseif ($onlyWithExpiry) {
            $domain[] = ['itds_expired', '!=', false];
        }

        $records = collect();
        $offset = 0;
        do {
            $page = $this->odoo->searchRead('stock.quant', $domain, self::QUANT_FIELDS, $batchSize, $offset, '', [
                'search_default_internal_loc' => 1,
                'search_disable_custom_filters' => true,
            ]);
            $rows = Arr::get($page, 'records', []) ?? [];
            $records = $records->merge($rows);
            $offset += $batchSize;
        } while (count($rows) >= $batchSize);

        return $records->map(fn ($item) => static::mapQuantRow($item))
            ->groupBy(fn ($row) => $row['id'].'|'.($row['lot'] ?? '').'|'.($row['expired'] ?? '').'|'.($row['location'] ?? ''))
            ->map(function ($group) {
                $first = $group->first();
                $first['quantity'] = $group->sum('quantity');

                return $first;
            })
            ->values()
            ->sortBy([
                ['code', 'asc'],
                ['lot', 'asc'],
            ])
            ->values();
    }

    /**
     * Semua lot stok dengan ED tidak lebih dari 6 bulan setelah tanggal
     * acuan (termasuk sudah expired), qty > 0, untuk lokasi terpilih.
     * Acuan tanggal dan ED yang ditampilkan memakai Asia/Jakarta: nilai
     * Odoo (UTC) dikonversi ke Jakarta, sedangkan cutoff untuk domain
     * Odoo dikirim balik sebagai UTC. Filter cutoff dikirim ke domain
     * Odoo lewat lotBulk(), lalu disaring lagi di PHP per tanggal Jakarta.
     * Bila $allExpiries true, batas atas 6 bulan ditiadakan: semua lot
     * yang punya ED dikembalikan.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function expiringLots(array|string|null $locations = [], ?CarbonInterface $referenceDate = null, bool $allExpiries = false): Collection
    {
        $reference = $referenceDate !== null
            ? Carbon::instance($referenceDate)->setTimezone('Asia/Jakarta')->startOfDay()
            : Carbon::today('Asia/Jakarta');
        $cutoffDate = $reference->copy()->addMonths(6)->toDateString();
        $cutoffUtc = $reference->copy()->addMonths(6)->endOfDay()->setTimezone('UTC')->format('Y-m-d H:i:s');

        return $this->lotBulk($locations, 2000, $allExpiries ? null : $cutoffUtc, $allExpiries)
            ->map(function (array $row) {
                [$expiryDate, $monthOnly] = self::parseStockExpiry($row['expired_ori'] ?? $row['expired'] ?? null);
                $lot = self::normalizeLot((string) ($row['lot'] ?? ''));

                return [
                    'key' => ($row['id'] ?? '').'|'.$lot.'|'.($row['location'] ?? '').'|'.($expiryDate ?? ''),
                    'product_id' => $row['id'] ?? null,
                    'code' => $row['code'] ?? '',
                    'name' => $row['name'] ?? '',
                    'lot' => $lot,
                    'location' => $row['location'] ?? '',
                    'quantity' => $row['quantity'] ?? 0,
                    'expiry_date' => $expiryDate,
                    'expiry_is_month_only' => $monthOnly,
                ];
            })
            ->filter(fn (array $row): bool => (float) ($row['quantity'] ?? 0) > 0
                && $row['expiry_date'] !== null
                && ($allExpiries || $row['expiry_date'] <= $cutoffDate))
            // Lot yang sama setelah titik/koma dibuang (mis. "F2A1." dan
            // "F2A1", atau "0104," dan "0104") dengan ED + lokasi sama
            // digabung, qty-nya dijumlahkan — sama seperti
            // mergeStockLots() di ED Pendek.
            ->groupBy(fn (array $row): string => ($row['product_id'] ?? '').'|'.$row['lot'].'|'.$row['location'].'|'.$row['expiry_date'].'|'.($row['expiry_is_month_only'] ? '1' : '0'))
            ->map(function ($group) {
                $first = $group->first();
                $first['quantity'] = $group->sum('quantity');

                return $first;
            })
            ->values()
            ->sortBy([
                ['code', 'asc'],
                ['expiry_date', 'asc'],
                ['lot', 'asc'],
            ])
            ->values();
    }

    /**
     * Bersihkan nama lot dari titik dan koma (termasuk yang menempel
     * di ujung, mis. "F2A1." / "0104,") dan karakter tak terlihat.
     * Berbasis EdPendekController::normalizeStockLot(), ditambah koma
     * agar varian lot yang sama tidak terduplikasi di daftar ini.
     */
    private static function normalizeLot(string $lot): string
    {
        $lot = (string) preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $lot);

        return trim(str_replace(['.', ','], '', $lot));
    }

    /**
     * Parse ED dari baris stok menjadi [tanggal Y-m-d|null, flag
     * bulan-saja]. Nilai mentah Odoo ("YYYY-MM-DD[ H:i:s]" dalam UTC)
     * dikonversi ke Asia/Jakarta; format bertitik ("YYYY.MM.DD"/
     * "YYYY.MM") sudah berupa tanggal kalender sehingga dipakai apa
     * adanya. Salinan dari EdPendekController::parseStockExpiry()
     * ditambah konversi timezone agar service ini mandiri.
     *
     * @return array{0: string|null, 1: bool}
     */
    private static function parseStockExpiry(mixed $expired): array
    {
        $value = trim((string) ($expired ?? ''));

        if ($value === '' || strcasecmp($value, 'False') === 0) {
            return [null, false];
        }

        try {
            if (preg_match('/^(\d{4})\.(\d{2})\.(\d{2})$/', $value, $m) === 1) {
                return [Carbon::createFromFormat('Y-m-d', "{$m[1]}-{$m[2]}-{$m[3]}")->toDateString(), false];
            }

            if (preg_match('/^(\d{4})\.(\d{2})$/', $value, $m) === 1) {
                return [Carbon::create((int) $m[1], (int) $m[2], 1)->endOfMonth()->toDateString(), true];
            }

            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?/', $value, $m) === 1) {
                $dateTime = Carbon::createFromFormat(
                    '!Y-m-d H:i:s',
                    sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4] ?? '00', $m[5] ?? '00', $m[6] ?? '00'),
                    'UTC'
                );

                return [$dateTime->setTimezone('Asia/Jakarta')->toDateString(), false];
            }
        } catch (\Throwable) {
            return [null, false];
        }

        return [null, false];
    }

    private static function mapQuantRow(array $item): array
    {
        $loc = get_name($item['location_id'] ?? null);
        // Detail stock sengaja tampilkan nama lot apa adanya (termasuk titik/koma
        // di ujung seperti "22E2." / "22E2,") karena itu penanda unik Odoo yang
        // dibutuhkan untuk cek lot saat tarik DO. Jangan pakai clean_lot_name di sini.
        $lot = trim((string) (get_name($item['lot_id'] ?? null) ?? ''));
        $pecah_code = pecah_code($item['product_id'] ?? null);
        $id = $pecah_code[0];
        $code = $pecah_code[1];
        $name = $pecah_code[2];
        $expired = $item['itds_expired'] ?? null;
        $expired_ori = $expired;
        try {
            $expired = odoo_datetime($expired, 'Y.m.d');
        } catch (\Throwable) {
            // biarkan format mentah bila gagal parse
        }

        return [
            'id' => $id,
            'quantity' => $item['quantity'] ?? 0,
            'code' => $code,
            'name' => $name,
            'location' => $loc,
            'lot' => $lot,
            'expired' => $expired,
            'expired_ori' => $expired_ori,
            'original' => $item,
        ];
    }

    public static function getLocationAlias(string $code): string
    {
        return match (strtolower($code)) {
            'center' => 'CENTER',
            'cbb' => 'CIBUBUR',
            'krtn' => 'KARANTINA',
            'badstock' => 'BADSTOCK',
            'demo' => 'DEMO',
            default => $code,
        };
    }

    /**
     * @return array<int, array|string>
     */
    private static function internalDomain(array $locations): array
    {
        return array_merge(
            [['location_id.usage', '=', 'internal']],
            self::locationOr([], $locations),
        );
    }

    /**
     * Susun OR `location_id ilike X` — 0 lokasi = tanpa filter,
     * 1 lokasi = satu kondisi, N lokasi = prefix N-1 `'|'`.
     *
     * @return array<int, array|string>
     */
    private static function locationOr(array $domain, array $locations): array
    {
        if ($locations === []) {
            return $domain;
        }

        $conds = array_map(fn ($loc) => ['location_id', 'ilike', $loc], $locations);
        $ors = array_fill(0, count($conds) - 1, '|');

        return array_merge($domain, $ors, $conds);
    }

    /** @return array<int, string> */
    private static function normalizeLocations(array|string|null $locations): array
    {
        if (! is_array($locations)) {
            $locations = $locations === null || $locations === '' ? [] : array_values(array_filter(array_map('trim', explode(',', (string) $locations))));
        }

        return array_values($locations);
    }
}
