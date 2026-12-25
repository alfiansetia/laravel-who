<?php

namespace App\Http\Controllers;

use App\Services\StockServices;
use Illuminate\Http\Request;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class StockController extends Controller
{
    public function index(Request $request, StockServices $stock)
    {
        if ($request->wantsJson()) {
            $locations = $this->normalizeLocations($request->input('location'));
            $data = $stock->getAll($locations);

            return $this->sendResponse($data);
        }

        return Inertia::render('Stock/Index', [
            'title' => 'Data Stock',
            'filters' => $request->only(['search', 'location']),
        ]);
    }

    public function lot(Request $request, int $id, StockServices $stock)
    {
        $limit = 10;
        if ($request->filled('limit')) {
            $limit = intval($request->limit);
        }
        $locations = $this->normalizeLocations($request->input('location'));
        $data = $stock->lot($id, $locations, $limit);

        if ($request->wantsJson()) {
            return $this->sendResponse($data);
        }

        return redirect()->back()->with('success', 'Success!');
    }

    /**
     * Menu Lot Expired: semua lot stok Odoo dengan ED ≤ 6 bulan dari hari
     * ini (termasuk sudah expired) untuk lokasi terpilih; ?period=all
     * menarik semua lot yang punya ED tanpa batas atas. Halaman Inertia
     * publik seperti Stock; penyaringan periode (< 6 bulan, < 3 bulan,
     * bulan ini, sudah expired) dilakukan di frontend.
     */
    public function lotExpired(Request $request, StockServices $stock)
    {
        if ($request->wantsJson()) {
            $locations = $this->normalizeLocations($request->input('location'));
            // period=all = semua lot yang punya ED; selain itu jendela ≤ 6 bulan.
            $data = $stock->expiringLots($locations, null, $request->input('period') === 'all');

            return $this->sendResponse($data);
        }

        return Inertia::render('LotExpired/Index', [
            'title' => 'Lot Expired',
            'filters' => $request->only(['location']),
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function normalizeLocations(mixed $input): array
    {
        if ($input === null || $input === '') {
            return [];
        }
        if (is_string($input)) {
            return array_values(array_filter(array_map('trim', explode(',', $input))));
        }
        if (is_array($input)) {
            $flat = [];
            foreach ($input as $item) {
                if (is_string($item) && str_contains($item, ',')) {
                    foreach (explode(',', $item) as $part) {
                        $part = trim($part);
                        if ($part !== '') {
                            $flat[] = $part;
                        }
                    }
                } elseif (is_string($item) || is_numeric($item)) {
                    $trimmed = trim((string) $item);
                    if ($trimmed !== '') {
                        $flat[] = $trimmed;
                    }
                }
            }

            return array_values($flat);
        }

        return [];
    }

    public function opname(Request $request, StockServices $stock)
    {
        $loc = $request->location ?? '';
        $locations = array_filter(array_map('trim', explode(',', $loc)));
        if (count($locations) < 1) {
            return $this->sendError('Location is required', [], 400);
        }

        $templatePath = public_path('master/master_opname.xlsx');
        $spreadsheet = IOFactory::load($templatePath);
        $templateSheet = $spreadsheet->getSheet(0);

        $currentMonth = date('F Y');
        $currentDate = date('d F Y');
        $currentTime = date('H-i-s');
        $cdakb = config('cdakb.opname');

        foreach ($locations as $loc_name) {
            $data = $stock->getAll([$loc_name]);

            // Clone template untuk sheet baru
            $currentSheet = clone $templateSheet;

            // Set Judul Sheet (Limit 31 Karakter & Sanitasi)
            $real_name = StockServices::getLocationAlias($loc_name);
            $safeTitle = str_replace(['*', ':', '/', '\\', '?', '[', ']'], '', $real_name);
            $currentSheet->setTitle(substr($safeTitle, 0, 31));

            $spreadsheet->addSheet($currentSheet);

            // === HEADER INFO ===
            $currentSheet->setCellValue('C4', ': '.$currentMonth);
            $currentSheet->setCellValue('C5', ': '.$real_name);
            $currentSheet->setCellValue('C6', ': '.$currentDate);

            // === ITEMS LOGIC ===
            $startRow = 9;
            $itemsCount = count($data);
            $minRows = 30;
            $totalLines = max($itemsCount, $minRows);

            // Row 9 adalah base style
            $baseStyle = $currentSheet->getStyle("A{$startRow}:I{$startRow}");
            $baseRowHeight = $currentSheet->getRowDimension($startRow)->getRowHeight();

            // Masukkan baris baru jika lebih dari 1 baris dibutuhkan
            if ($totalLines > 1) {
                $currentSheet->insertNewRowBefore($startRow + 1, $totalLines - 1);
            }

            // Terapkan style ke seluruh range tabel sekaligus (Row 9 hingga baris terakhir)
            // Ini jauh lebih stabil untuk menduplikasi alignment tiap kolom secara tepat.
            $lastRow = $startRow + $totalLines - 1;
            $currentSheet->duplicateStyle($baseStyle, "A{$startRow}:I{$lastRow}");

            // Loop hanya untuk mengisi data dan mengatur tinggi baris
            for ($i = 0; $i < $totalLines; $i++) {
                $currentRow = $startRow + $i;
                $currentSheet->getRowDimension($currentRow)->setRowHeight(-1);

                if ($i < $itemsCount) {
                    $item = $data[$i];
                    $currentSheet->setCellValue("A{$currentRow}", $i + 1);
                    $currentSheet->getCell("B{$currentRow}")->setValueExplicit($item['code'], DataType::TYPE_STRING);
                    $currentSheet->getCell("C{$currentRow}")->setValueExplicit($item['name'], DataType::TYPE_STRING);
                    $currentSheet->setCellValue("E{$currentRow}", 'EA');
                    $currentSheet->setCellValue("F{$currentRow}", $item['quantity']);

                    $currentSheet->getStyle("B{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                    $currentSheet->getStyle("B{$currentRow}")->getAlignment()->setWrapText(true);
                    $currentSheet->getStyle("C{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                    $currentSheet->getStyle("C{$currentRow}")->getAlignment()->setWrapText(true);
                } else {
                    // Baris kosong (style border dan alignment sudah terduplikasi di atas)
                    $currentSheet->setCellValue("A{$currentRow}", '');
                    $currentSheet->setCellValue("B{$currentRow}", '');
                    $currentSheet->setCellValue("C{$currentRow}", '');
                    $currentSheet->setCellValue("D{$currentRow}", '');
                    $currentSheet->setCellValue("E{$currentRow}", '');
                    $currentSheet->setCellValue("F{$currentRow}", '');
                }
            }

            // CDAKB Logic: Default di I19 akan terdorong otomatis ke bawah
            // Karena kita insert ($totalLines - 1) baris di atasnya
            $cdakb_row_idx = 19 + ($totalLines - 1);
            $cdakb_cell = "I{$cdakb_row_idx}";

            $currentSheet->setCellValue($cdakb_cell, $cdakb);
            $currentSheet->getStyle($cdakb_cell)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }

        // Hapus sheet template asli jika ada setidaknya satu sheet baru yang ditambahkan
        if ($spreadsheet->getSheetCount() > 1) {
            $spreadsheet->removeSheetByIndex(0);
        }

        $filename = "Stock Opname {$currentDate} {$currentTime}.xlsx";
        $outputPath = storage_path('app/temp/'.$filename);
        if (! file_exists(dirname($outputPath))) {
            mkdir(dirname($outputPath), 0775, true);
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($outputPath);

        return response()->download($outputPath)->deleteFileAfterSend();
    }

    public function opnameLot(Request $request, StockServices $stock)
    {
        set_time_limit(300);

        $loc = $request->location ?? '';
        $locations = array_filter(array_map('trim', explode(',', $loc)));
        if (count($locations) < 1) {
            return $this->sendError('Location is required', [], 400);
        }

        $templatePath = public_path('master/master_opname.xlsx');
        $spreadsheet = IOFactory::load($templatePath);
        $templateSheet = $spreadsheet->getSheet(0);

        $currentMonth = date('F Y');
        $currentDate = date('d F Y');
        $currentTime = date('H-i-s');
        $cdakb = config('cdakb.opname');

        foreach ($locations as $loc_name) {
            // 1 bulk call per lokasi (bukan 1 call per produk)
            $data = $stock->lotBulk([$loc_name])->values();

            // Clone template untuk sheet baru
            $currentSheet = clone $templateSheet;

            // Set Judul Sheet (Limit 31 Karakter & Sanitasi)
            $real_name = StockServices::getLocationAlias($loc_name);
            $safeTitle = str_replace(['*', ':', '/', '\\', '?', '[', ']'], '', $real_name);
            $currentSheet->setTitle(substr($safeTitle, 0, 31));

            $spreadsheet->addSheet($currentSheet);

            // === HEADER INFO ===
            $currentSheet->setCellValue('C4', ': '.$currentMonth);
            $currentSheet->setCellValue('C5', ': '.$real_name);
            $currentSheet->setCellValue('C6', ': '.$currentDate);

            // === ITEMS LOGIC (1 lot = 1 baris) ===
            $startRow = 9;
            $itemsCount = count($data);
            $minRows = 30;
            $totalLines = max($itemsCount, $minRows);

            // Row 9 adalah base style
            $baseStyle = $currentSheet->getStyle("A{$startRow}:I{$startRow}");

            // Masukkan baris baru jika lebih dari 1 baris dibutuhkan
            if ($totalLines > 1) {
                $currentSheet->insertNewRowBefore($startRow + 1, $totalLines - 1);
            }

            // Terapkan style ke seluruh range tabel sekaligus (Row 9 hingga baris terakhir)
            $lastRow = $startRow + $totalLines - 1;
            $currentSheet->duplicateStyle($baseStyle, "A{$startRow}:I{$lastRow}");

            // Loop hanya untuk mengisi data dan mengatur tinggi baris
            for ($i = 0; $i < $totalLines; $i++) {
                $currentRow = $startRow + $i;
                $currentSheet->getRowDimension($currentRow)->setRowHeight(-1);

                if ($i < $itemsCount) {
                    $item = $data[$i];
                    $lotLabel = ! empty($item['lot']) ? $item['lot'] : '-';
                    if (! empty($item['expired']) && $item['expired'] !== 'False') {
                        $lotLabel .= '/'.$item['expired'];
                    }
                    $currentSheet->setCellValue("A{$currentRow}", $i + 1);
                    $currentSheet->getCell("B{$currentRow}")->setValueExplicit($item['code'], DataType::TYPE_STRING);
                    $currentSheet->getCell("C{$currentRow}")->setValueExplicit($item['name'], DataType::TYPE_STRING);
                    $currentSheet->getCell("D{$currentRow}")->setValueExplicit($lotLabel, DataType::TYPE_STRING);
                    $currentSheet->setCellValue("E{$currentRow}", 'EA');
                    $currentSheet->setCellValue("F{$currentRow}", $item['quantity']);

                    $currentSheet->getStyle("B{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                    $currentSheet->getStyle("B{$currentRow}")->getAlignment()->setWrapText(true);
                    $currentSheet->getStyle("C{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                    $currentSheet->getStyle("C{$currentRow}")->getAlignment()->setWrapText(true);
                    $currentSheet->getStyle("D{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                    $currentSheet->getStyle("D{$currentRow}")->getAlignment()->setWrapText(true);
                } else {
                    // Baris kosong (style border dan alignment sudah terduplikasi di atas)
                    $currentSheet->setCellValue("A{$currentRow}", '');
                    $currentSheet->setCellValue("B{$currentRow}", '');
                    $currentSheet->setCellValue("C{$currentRow}", '');
                    $currentSheet->setCellValue("D{$currentRow}", '');
                    $currentSheet->setCellValue("E{$currentRow}", '');
                    $currentSheet->setCellValue("F{$currentRow}", '');
                }
            }

            // CDAKB Logic: Default di I19 akan terdorong otomatis ke bawah
            $cdakb_row_idx = 19 + ($totalLines - 1);
            $cdakb_cell = "I{$cdakb_row_idx}";

            $currentSheet->setCellValue($cdakb_cell, $cdakb);
            $currentSheet->getStyle($cdakb_cell)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }

        // Hapus sheet template asli jika ada setidaknya satu sheet baru yang ditambahkan
        if ($spreadsheet->getSheetCount() > 1) {
            $spreadsheet->removeSheetByIndex(0);
        }

        $filename = "Stock Opname Lot {$currentDate} {$currentTime}.xlsx";
        $outputPath = storage_path('app/temp/'.$filename);
        if (! file_exists(dirname($outputPath))) {
            mkdir(dirname($outputPath), 0775, true);
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($outputPath);

        return response()->download($outputPath)->deleteFileAfterSend();
    }
}
