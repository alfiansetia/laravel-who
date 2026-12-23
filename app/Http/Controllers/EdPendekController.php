<?php

namespace App\Http\Controllers;

use App\Models\EdPendek;
use App\Models\Product;
use App\Services\StockServices;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EdPendekController extends Controller
{
    public function __construct()
    {
        $this->middleware('env_auth')->only([
            'store',
            'update',
            'destroy',
            'destroy_batch',
            'moveDate',
            'importStock',
        ]);
    }

    public function index(Request $request): Response|JsonResponse
    {
        if ($this->isApi($request)) {
            $perPage = min((int) $request->input('per_page', 25), 200);
            $page = max((int) $request->input('page', 1), 1);

            $query = $this->applySearch(
                EdPendek::query(),
                $request->filled('search') ? trim($request->string('search')->toString()) : null
            );

            $reportDate = trim((string) $request->input('report_date', ''));
            if ($reportDate !== '' && Carbon::canBeCreatedFromFormat($reportDate, 'Y-m-d')) {
                $query->whereDate('report_date', $reportDate);
            }

            $total = (clone $query)->count();

            // Batch terbaru dulu; di dalam batch urut kode item, lalu ED dan nomor lot.
            $data = $query->with(['product:id,code,name', 'parentProduct:id,code,name'])
                ->orderByDesc('report_date')
                ->orderBy('item_code')
                ->orderBy('expiry_date')
                ->orderBy('lot_number')
                ->orderBy('id')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get();

            return response()->json([
                'data' => $data,
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => (int) ceil($total / $perPage),
            ]);
        }

        return Inertia::render('EdPendek/Index', [
            'title' => 'ED Pendek',
            'filters' => $request->only(['search', 'page', 'report_date']),
            'products' => Product::orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    public function show(Request $request, EdPendek $ed_pendek): JsonResponse
    {
        $ed_pendek->load(['product:id,code,name', 'parentProduct:id,code,name']);

        return $this->sendResponse($ed_pendek, 'Success!');
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $edPendek = EdPendek::create($this->validatedData($request));

        if ($this->isApi($request)) {
            return $this->sendResponse($edPendek, 'ED Pendek berhasil ditambahkan.');
        }

        return redirect()->route('ed_pendeks.index')->with('success', 'ED Pendek berhasil ditambahkan.');
    }

    public function update(Request $request, EdPendek $ed_pendek): JsonResponse|RedirectResponse
    {
        $ed_pendek->update($this->validatedData($request));

        if ($this->isApi($request)) {
            return $this->sendResponse($ed_pendek->fresh(), 'ED Pendek berhasil diperbarui.');
        }

        return redirect()->route('ed_pendeks.index')->with('success', 'ED Pendek berhasil diperbarui.');
    }

    public function destroy(Request $request, EdPendek $ed_pendek): JsonResponse|RedirectResponse
    {
        $ed_pendek->delete();

        if ($this->isApi($request)) {
            return $this->sendResponse($ed_pendek, 'ED Pendek berhasil dihapus.');
        }

        return redirect()->route('ed_pendeks.index')->with('success', 'ED Pendek berhasil dihapus.');
    }

    public function destroy_batch(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer', 'exists:ed_pendeks,id'],
        ]);

        $deleted = EdPendek::whereIn('id', $data['ids'])->delete();

        if ($this->isApi($request)) {
            return $this->sendResponse(['deleted_count' => $deleted], 'ED Pendek berhasil dihapus.');
        }

        return redirect()->route('ed_pendeks.index')->with('success', 'ED Pendek berhasil dihapus.');
    }

    /**
     * Pindahkan tanggal laporan baris terpilih secara massal ke
     * report_date baru, untuk memperbaiki salah tanggal saat import
     * tanpa harus mengedit satu per satu.
     */
    public function moveDate(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:ed_pendeks,id'],
            'report_date' => ['required', 'date_format:Y-m-d'],
        ]);

        $updated = EdPendek::query()->whereIn('id', $data['ids'])->count();

        EdPendek::query()
            ->whereIn('id', $data['ids'])
            ->update(['report_date' => $data['report_date']]);

        $result = [
            'updated_count' => $updated,
            'report_date' => $data['report_date'],
        ];

        if ($this->isApi($request)) {
            return $this->sendResponse($result, "Berhasil memindahkan {$updated} ED Pendek ke tanggal {$data['report_date']}.");
        }

        return redirect()->route('ed_pendeks.index')->with('success', "Berhasil memindahkan {$updated} ED Pendek.");
    }

    /**
     * JSON: semua baris ED Pendek pada satu report_date tanpa paging
     * (untuk tab "Tanggal Sebelumnya" di modal import dan tampilan
     * laporan statis ala print di index), urut sama persis dengan
     * print/export lewat reportRows(); search mengikuti filter tabel.
     */
    public function byDate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'report_date' => ['required', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $search = $request->filled('search') ? trim($request->string('search')->toString()) : null;
        $rows = $this->reportRows($data['report_date'], $search);
        $rows->load(['product:id,code,name', 'parentProduct:id,code,name']);

        return $this->sendResponse($rows, 'Success!');
    }

    /**
     * JSON: daftar produk dari stok Odoo (lotBulk) untuk opsi select produk
     * di modal import. Sengaja tanpa lot (ringan, dimuat sekali saat modal
     * dibuka) — detail lot diambil lewat stockLots() saat produk dipilih.
     * Lokasi mengikuti pilihan seperti halaman Stock (default `center`).
     */
    public function stockProducts(Request $request, StockServices $stock): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'location' => ['nullable'],
        ]);

        $locations = $this->stockLocations($data['location'] ?? null);
        $q = trim((string) ($data['q'] ?? ''));

        $lots = $stock->lotBulk($locations);

        if ($q !== '') {
            $lots = $lots->filter(fn (array $row): bool => mb_stripos((string) ($row['code'] ?? ''), $q) !== false
                || mb_stripos((string) ($row['name'] ?? ''), $q) !== false);
        }

        $localProductIds = Product::query()->get(['id', 'code'])
            ->mapWithKeys(fn (Product $product): array => [$this->normalizeCode((string) $product->code) => $product->id]);

        $products = $lots
            ->groupBy(fn (array $row): string => ($row['id'] ?? 0).'|'.($row['code'] ?? '').'|'.($row['name'] ?? ''))
            ->map(function ($group) use ($localProductIds): array {
                $first = $group->first();

                return [
                    'odoo_id' => $first['id'] ?? null,
                    'product_id' => $localProductIds[$this->normalizeCode((string) ($first['code'] ?? ''))] ?? null,
                    'code' => $first['code'] ?? '',
                    'name' => $first['name'] ?? '',
                    'total_qty' => $group->sum('quantity'),
                    'lot_count' => $group->count(),
                ];
            })
            ->sortBy('code')
            ->values();

        return $this->sendResponse($products, 'Success!');
    }

    /**
     * JSON: detail lot/ED/qty satu produk dari stok Odoo untuk modal import.
     * Dipanggil sekali saat produk dipilih (onchange/tombol Cari), bukan per ketikan.
     */
    public function stockLots(Request $request, StockServices $stock): JsonResponse
    {
        $data = $request->validate([
            'odoo_id' => ['required', 'integer'],
            'location' => ['nullable'],
        ]);

        $locations = $this->stockLocations($data['location'] ?? null);
        $odooId = (int) $data['odoo_id'];

        $lots = $stock->lotBulk($locations)
            ->filter(fn (array $row): bool => (int) ($row['id'] ?? 0) === $odooId)
            ->values();

        $first = $lots->first();

        if ($first === null) {
            return $this->sendResponse([
                'odoo_id' => $odooId,
                'product_id' => null,
                'code' => '',
                'name' => '',
                'lots' => [],
            ], 'Success!');
        }

        $localProductId = Product::query()
            ->get(['id', 'code'])
            ->first(fn (Product $product): bool => $this->normalizeCode((string) $product->code) === $this->normalizeCode((string) ($first['code'] ?? '')))?->id;

        return $this->sendResponse([
            'odoo_id' => $odooId,
            'product_id' => $localProductId,
            'code' => $first['code'] ?? '',
            'name' => $first['name'] ?? '',
            'lots' => $this->mergeStockLots($lots),
        ], 'Success!');
    }

    /**
     * JSON: semua lot stok Odoo lintas produk dengan ED tidak lebih dari
     * 6 bulan setelah tanggal laporan (termasuk sudah expired), qty > 0,
     * untuk lokasi terpilih. Sumbernya stock.quant (lot_id + location_id
     * + itds_expired sekaligus) — bukan stock.production.lot yang tidak
     * punya lokasi/ED per lokasi. Filter cutoff dikirim ke domain Odoo,
     * lalu disaring lagi di PHP per tanggal lokal agar selisih zona
     * waktu tidak menggeser batas 6 bulan.
     */
    public function stockExpiring(Request $request, StockServices $stock): JsonResponse
    {
        $data = $request->validate([
            'report_date' => ['nullable', 'date_format:Y-m-d'],
            'location' => ['nullable'],
        ]);

        $reportDate = Carbon::parse($data['report_date'] ?? now()->toDateString())->startOfDay();
        // addMonths (overflow) sama seperti perilaku setMonth di frontend.
        $cutoffDate = $reportDate->copy()->addMonths(6)->toDateString();

        $locations = $this->stockLocations($data['location'] ?? null);

        $lots = $stock->lotBulk($locations, 2000, Carbon::parse($cutoffDate)->endOfDay()->format('Y-m-d H:i:s'))
            ->filter(function (array $row) use ($cutoffDate): bool {
                if ((float) ($row['quantity'] ?? 0) <= 0) {
                    return false;
                }

                [$expiryDate] = $this->parseStockExpiry($row['expired'] ?? null);

                return $expiryDate !== null && $expiryDate <= $cutoffDate;
            })
            ->values();

        $localProductIds = Product::query()->get(['id', 'code'])
            ->mapWithKeys(fn (Product $product): array => [$this->normalizeCode((string) $product->code) => $product->id]);

        $rows = $lots
            ->groupBy(fn (array $row): string => ($row['id'] ?? 0).'|'.($row['code'] ?? '').'|'.($row['name'] ?? ''))
            ->flatMap(function ($group) use ($localProductIds): array {
                $first = $group->first();
                $code = (string) ($first['code'] ?? '');
                $productId = $localProductIds[$this->normalizeCode($code)] ?? null;

                return array_map(fn (array $lot): array => [
                    'odoo_id' => $first['id'] ?? null,
                    'product_id' => $productId,
                    'code' => $code,
                    'name' => (string) ($first['name'] ?? ''),
                    'lot' => $lot['lot'],
                    'expiry_date' => $lot['expiry_date'],
                    'expiry_is_month_only' => $lot['expiry_is_month_only'],
                    'quantity' => $lot['quantity'],
                    'location' => $lot['location'],
                ], $this->mergeStockLots($group));
            })
            ->sortBy([
                ['code', 'asc'],
                ['expiry_date', 'asc'],
                ['lot', 'asc'],
            ])
            ->values();

        return $this->sendResponse($rows, 'Success!');
    }

    /**
     * Simpan baris lot terpilih dari stok sebagai snapshot ED Pendek.
     * Lot yang sama pada report_date yang sama dilewati (duplicate-safe),
     * sisanya di-import dalam satu transaksi.
     */
    public function importStock(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'report_date' => ['nullable', 'date_format:Y-m-d'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.item_code' => ['required', 'string', 'max:100'],
            'items.*.description' => ['nullable', 'string'],
            'items.*.parent_code' => ['nullable', 'string', 'max:100'],
            'items.*.lot_number' => ['required', 'string', 'max:100'],
            'items.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'items.*.expiry_is_month_only' => ['nullable', 'boolean'],
            'items.*.qty' => ['nullable', 'integer', 'min:0'],
            'items.*.remark' => ['nullable', 'string', 'max:255'],
        ]);

        $reportDate = $data['report_date'] ?? now()->toDateString();
        $imported = 0;
        $skipped = 0;
        $skippedItems = [];

        DB::transaction(function () use ($data, $reportDate, &$imported, &$skipped, &$skippedItems): void {
            // Validasi duplikat dinormalisasi (item + lot pada tanggal tsb):
            // lot lama bertitik ("F2A1.") tetap terdeteksi sama dengan
            // "F2A1", dan beda huruf/spasi pinggir tidak membuat lolos.
            $existingKeys = [];
            foreach (EdPendek::query()
                ->whereDate('report_date', $reportDate)
                ->get(['item_code', 'lot_number']) as $existing) {
                $existingKeys[$this->importDuplicateKey((string) $existing->item_code, (string) $existing->lot_number)] = true;
            }

            foreach ($data['items'] as $item) {
                $row = $this->prepareRow(array_merge($item, ['report_date' => $reportDate]));
                $key = $this->importDuplicateKey((string) $row['item_code'], (string) $row['lot_number']);

                if (isset($existingKeys[$key])) {
                    $skipped++;
                    $skippedItems[] = [
                        'item_code' => $row['item_code'],
                        'lot_number' => $row['lot_number'],
                    ];

                    continue;
                }

                EdPendek::create($row);
                $existingKeys[$key] = true;
                $imported++;
            }
        });

        $result = [
            'imported_count' => $imported,
            'skipped_count' => $skipped,
            'skipped_items' => $skippedItems,
            'report_date' => $reportDate,
        ];

        if ($this->isApi($request)) {
            return $this->sendResponse($result, "Berhasil import {$imported} lot ke ED Pendek.");
        }

        return redirect()->route('ed_pendeks.index')->with('success', "Berhasil import {$imported} lot ke ED Pendek.");
    }

    /**
     * Cetak laporan weekly untuk satu report_date (Blade, di luar Inertia).
     * Pola barisnya mengikuti template ed_pendek.xlsx: tiap item dijeda
     * 1 baris kosong, lot lanjutan item yang sama tanpa nomor baru; bila
     * data kurang dari baris template 9-46 sisanya tetap ditampilkan
     * kosong (di view), bila lebih barisnya bertambah apa adanya.
     */
    public function print(Request $request): View|RedirectResponse
    {
        $data = $request->validate([
            'report_date' => ['required', 'date_format:Y-m-d'],
        ]);

        $rows = $this->reportRows($data['report_date']);

        if ($rows->isEmpty()) {
            return redirect()->route('ed_pendeks.index')
                ->with('error', 'Tidak ada data ED Pendek pada tanggal tersebut.');
        }

        return view('ed-pendek.print', [
            'rows' => $rows,
            'reportDate' => Carbon::parse($data['report_date'])->startOfDay(),
        ]);
    }

    /**
     * Export Excel dari template public/master/ed_pendek.xlsx. Nama sheet
     * dan F7 diisi tanggal laporan. Baris template 9-46 dipertahankan apa
     * adanya bila data kurang; bila lebih, baris baru disisipkan sebelum
     * footer dengan style yang sama. Tiap item dijeda 1 baris kosong;
     * lot lanjutan item yang sama langsung mengisi Lot/Ed dan Qty tanpa
     * nomor/item/description baru.
     */
    public function exportExcel(Request $request): BinaryFileResponse|RedirectResponse
    {
        $data = $request->validate([
            'report_date' => ['required', 'date_format:Y-m-d'],
        ]);

        $reportDate = Carbon::parse($data['report_date'])->startOfDay();

        $rows = $this->reportRows($data['report_date']);

        if ($rows->isEmpty()) {
            return redirect()->route('ed_pendeks.index')
                ->with('error', 'Tidak ada data ED Pendek pada tanggal tersebut.');
        }

        $templatePath = public_path('master/ed_pendek.xlsx');
        if (! is_file($templatePath)) {
            abort(500, 'Template ed_pendek.xlsx tidak ditemukan.');
        }

        $spreadsheet = IOFactory::load($templatePath);
        $sheet = $spreadsheet->getActiveSheet();

        $dateLabel = $reportDate->locale('id')->translatedFormat('d M Y');
        $sheet->setTitle($dateLabel);
        $sheet->setCellValue('F7', 'Tgl : '.$dateLabel);

        // Susun baris fisik: 1 baris per lot + 1 baris kosong antar item.
        $lines = [];
        $prevItemCode = null;
        $no = 0;
        foreach ($rows as $row) {
            $isFirstOfItem = $row->item_code !== $prevItemCode;
            if ($isFirstOfItem) {
                $no++;
            }
            $lines[] = [
                'row' => $row,
                'no' => $isFirstOfItem ? $no : null,
                'first' => $isFirstOfItem,
                'spacer_before' => $isFirstOfItem && $prevItemCode !== null,
            ];
            if ($isFirstOfItem) {
                $prevItemCode = $row->item_code;
            }
        }

        $physicalRows = count($lines) + max(0, $no - 1);
        $templateCapacity = 46 - 9 + 1;
        if ($physicalRows > $templateCapacity) {
            $extraRows = $physicalRows - $templateCapacity;
            $sheet->insertNewRowBefore(47, $extraRows);
            $lastTemplateRow = 46 + $extraRows;
            // Style baris tengah template untuk semua baris tambahan,
            // lalu tutup border bawah hanya di baris terakhir.
            $sheet->duplicateStyle($sheet->getStyle('A45:F45'), "A46:F{$lastTemplateRow}");
            for ($r = 47; $r <= $lastTemplateRow; $r++) {
                $sheet->getRowDimension($r)->setRowHeight(15);
            }
            foreach (range('A', 'F') as $column) {
                $sheet->getStyle("{$column}{$lastTemplateRow}")
                    ->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN);
            }
        }

        $excelRow = 9;
        foreach ($lines as $line) {
            if ($line['spacer_before']) {
                $excelRow++;
            }

            /** @var EdPendek $row */
            $row = $line['row'];

            // Status ED sadar month_only (model): ED bulan-saja
            // dibandingkan per bulan, bukan per tanggal simpanan.
            $expiryStatus = $row->expiryStatus($reportDate);
            $expired = $expiryStatus === 'expired';
            $nearExpired = $expiryStatus === 'near';

            if ($line['first']) {
                $sheet->setCellValue("A{$excelRow}", $line['no']);
                $sheet->getCell("B{$excelRow}")
                    ->setValueExplicit((string) $row->item_code, DataType::TYPE_STRING);

                $description = trim((string) ($row->description ?? ''));
                if ($row->parent_code) {
                    $richText = new RichText;
                    if ($description !== '') {
                        $run = $richText->createTextRun($description);
                        $runFont = $run->getFont();
                        $runFont->setName('Cambria');
                        $runFont->setSize(11);
                        $runFont->setColor(new Color('FF000000'));
                    }
                    $parentRun = $richText->createTextRun(($description !== '' ? ' ' : '').'(Dalam Unit '.$row->parent_code.')');
                    $parentFont = $parentRun->getFont();
                    $parentFont->setName('Cambria');
                    $parentFont->setSize(11);
                    $parentFont->setColor(new Color('FFFF0000'));
                    $sheet->setCellValue("C{$excelRow}", $richText);
                } else {
                    $sheet->getCell("C{$excelRow}")
                        ->setValueExplicit($description, DataType::TYPE_STRING);
                }
            }

            $lotEd = (string) $row->lot_number;
            if ($row->expiry_date !== null) {
                $lotEd .= ' / Ed. '.$row->expiry_date->format($row->expiry_is_month_only ? 'Y.m' : 'Y.m.d');
            }
            $sheet->getCell("D{$excelRow}")->setValueExplicit($lotEd, DataType::TYPE_STRING);
            $sheet->setCellValue("E{$excelRow}", (int) $row->qty);

            $remark = trim((string) ($row->remark ?? ''));
            if ($remark === '' && $expired) {
                $remark = 'Expired';
            }
            $sheet->setCellValue("F{$excelRow}", $remark === '' ? null : $remark);

            $qtyStyle = $sheet->getStyle("E{$excelRow}");
            $qtyStyle->getNumberFormat()->setFormatCode('#,##0');
            if ($expired) {
                $qtyStyle->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FF0000');
            } elseif ($nearExpired) {
                $qtyStyle->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFFF00');
            }

            $remarkFont = $sheet->getStyle("F{$excelRow}")->getFont();
            $remarkFont->setColor(new Color($expired ? 'FFFF0000' : 'FF000000'));
            $remarkFont->setBold($expired);

            $excelRow++;
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'ed-pendek-');
        (new XlsxWriter($spreadsheet))->save($tempPath);

        return response()->download($tempPath, 'ed-pendek-'.$reportDate->format('Y-m-d').'.xlsx')
            ->deleteFileAfterSend(true);
    }

    /**
     * Semua baris ED Pendek pada satu report_date untuk print & export,
     * urut abjad berdasarkan kode produk (products.code); baris manual
     * tanpa produk mengikuti item_code snapshot-nya. Di dalam produk
     * yang sama urut ED, lalu lot.
     *
     * @return Collection<int, EdPendek>
     */
    private function reportRows(string $reportDate, ?string $search = null): Collection
    {
        $query = $this->applySearch(
            EdPendek::query()
                ->from('ed_pendeks')
                ->leftJoin('products', 'products.id', '=', 'ed_pendeks.product_id')
                ->select('ed_pendeks.*')
                ->whereDate('ed_pendeks.report_date', $reportDate),
            $search
        );

        return $query->orderByRaw('LOWER(TRIM(COALESCE(products.code, ed_pendeks.item_code))) ASC')
            ->orderBy('ed_pendeks.item_code')
            ->orderBy('ed_pendeks.expiry_date')
            ->orderBy('ed_pendeks.lot_number')
            ->orderBy('ed_pendeks.id')
            ->get();
    }

    private function applySearch(Builder $query, ?string $search): Builder
    {
        if ($search === null || $search === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($search) {
            $q->where('item_code', 'like', "%{$search}%")
                ->orWhere('description', 'like', "%{$search}%")
                ->orWhere('lot_number', 'like', "%{$search}%")
                ->orWhere('parent_code', 'like', "%{$search}%")
                ->orWhere('remark', 'like', "%{$search}%");
        });
    }

    /**
     * Snapshot item_code/description dipaksa dari produk terpilih bila ada,
     * atau dari ketikan manual bila product_id kosong. ED bulan-saja disimpan
     * sebagai tanggal terakhir bulan tsb.
     *
     * @return array<string, mixed>
     */
    private function validatedData(Request $request): array
    {
        $data = $request->validate([
            'report_date' => ['required', 'date_format:Y-m-d'],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'item_code' => ['nullable', 'string', 'max:100', 'required_without:product_id'],
            'description' => ['nullable', 'string', 'required_without:product_id'],
            'parent_code' => ['nullable', 'string', 'max:100'],
            'lot_number' => ['required', 'string', 'max:100'],
            'expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'expiry_is_month_only' => ['nullable', 'boolean'],
            'qty' => ['nullable', 'integer', 'min:0'],
            'remark' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->prepareRow($data);
    }

    /**
     * Normalisasi satu baris ED Pendek (dipakai CRUD dan import stok):
     * snapshot dipaksa dari produk terpilih bila ada, atau dari ketikan
     * manual bila product_id kosong. ED bulan-saja disimpan sebagai
     * tanggal terakhir bulan tsb.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function prepareRow(array $data): array
    {
        $productId = isset($data['product_id']) && $data['product_id'] !== '' && $data['product_id'] !== null
            ? (int) $data['product_id']
            : null;
        $product = $productId ? Product::find($productId) : null;

        $data['product_id'] = $productId;
        if ($product) {
            // Produk dipilih: snapshot selalu dari produk itu (field readonly di form).
            $data['item_code'] = $this->cleanCode((string) $product->code);
            $data['description'] = $product->name ? trim((string) $product->name) : null;
        } else {
            // Tanpa produk: kode & description dari ketikan manual.
            $data['item_code'] = $this->cleanCode($data['item_code'] ?? '');
            $data['description'] = trim((string) ($data['description'] ?? '')) ?: null;
        }
        $data['parent_code'] = $this->cleanCode($data['parent_code'] ?? '') ?: null;
        $data['lot_number'] = $this->cleanCode($data['lot_number']);
        $data['expiry_is_month_only'] = (bool) ($data['expiry_is_month_only'] ?? false);
        $data['qty'] = (int) ($data['qty'] ?? 0);
        $data['remark'] = trim((string) ($data['remark'] ?? '')) ?: null;

        if ($data['expiry_is_month_only'] && ! empty($data['expiry_date'])) {
            $data['expiry_date'] = Carbon::parse($data['expiry_date'])->endOfMonth()->toDateString();
        }

        if (empty($data['expiry_date'])) {
            $data['expiry_date'] = null;
        }

        return $data;
    }

    /**
     * Normalisasi parameter lokasi stok: tidak dikirim = default `center`,
     * string kosong = semua lokasi, array/string lain = daftar lokasi itu.
     *
     * @return array<int, string>
     */
    private function stockLocations(mixed $rawLocation): array
    {
        if ($rawLocation === null) {
            return ['center'];
        }

        if ($rawLocation === '') {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($value): string => trim((string) $value),
            is_array($rawLocation) ? $rawLocation : [$rawLocation]
        ), fn (string $value): bool => $value !== ''));
    }

    private function normalizeCode(string $value): string
    {
        $cleaned = $this->cleanCode($value);
        $cleaned = (string) preg_replace('/\s*\.\s*/', '.', $cleaned);
        $cleaned = (string) preg_replace('/\s+/', ' ', $cleaned);

        return mb_strtolower(trim($cleaned));
    }

    /**
     * Gabung baris lot stok yang nomornya sama setelah titik dibuang
     * (mis. "F2A1." dan "F2A1"): qty dijumlah bila ED-nya sama; bila ED
     * berbeda baris tetap terpisah, titiknya tetap dibuang.
     *
     * @param  Collection<int, array<string, mixed>>  $lots
     * @return array<int, array<string, mixed>>
     */
    private function mergeStockLots(Collection $lots): array
    {
        $merged = [];
        $locationsByKey = [];

        foreach ($lots as $row) {
            [$expiryDate, $monthOnly] = $this->parseStockExpiry($row['expired'] ?? null);
            $lot = $this->normalizeStockLot((string) ($row['lot'] ?? ''));
            $key = mb_strtolower($lot).'|'.($expiryDate ?? '').'|'.($monthOnly ? '1' : '0');

            if (! isset($merged[$key])) {
                $merged[$key] = [
                    'lot' => $lot,
                    'location' => '',
                    'expiry_date' => $expiryDate,
                    'expiry_is_month_only' => $monthOnly,
                    'quantity' => 0,
                ];
                $locationsByKey[$key] = [];
            }

            $merged[$key]['quantity'] += $row['quantity'] ?? 0;

            $location = trim((string) ($row['location'] ?? ''));
            if ($location !== '' && ! in_array($location, $locationsByKey[$key], true)) {
                $locationsByKey[$key][] = $location;
            }
        }

        foreach ($merged as $key => $lotRow) {
            $merged[$key]['location'] = implode(', ', $locationsByKey[$key]);
        }

        return array_values($merged);
    }

    private function normalizeStockLot(string $lot): string
    {
        return trim(str_replace('.', '', $this->cleanCode($lot)));
    }

    /**
     * Kunci validasi duplikat import: item_code ternormalisasi + nomor lot
     * tanpa titik, dibandingkan tanpa membedakan huruf.
     */
    private function importDuplicateKey(string $itemCode, string $lotNumber): string
    {
        return $this->normalizeCode($itemCode).'|'.mb_strtolower($this->normalizeStockLot($lotNumber));
    }

    /**
     * Parse ED dari stok Odoo (umumnya "YYYY.MM.DD" atau "YYYY.MM")
     * menjadi [tanggal Y-m-d|null, flag bulan-saja].
     *
     * @return array{0: string|null, 1: bool}
     */
    private function parseStockExpiry(mixed $expired): array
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

            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) === 1) {
                return [Carbon::createFromFormat('Y-m-d', "{$m[1]}-{$m[2]}-{$m[3]}")->toDateString(), false];
            }
        } catch (\Throwable) {
            return [null, false];
        }

        return [null, false];
    }

    private function cleanCode(string $value): string
    {
        return trim((string) preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $value));
    }
}
