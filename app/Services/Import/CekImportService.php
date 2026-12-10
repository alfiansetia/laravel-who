<?php

namespace App\Services\Import;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class CekImportService
{
    public const START_ROW = 15;

    public const END_ROW = 38;

    /**
     * Label sel RI: "RI : NAMA" bila tunggal, "RI (n) : NAMA" bila 1 PO punya >1 RI.
     */
    public static function riLabel(string $riName, ?int $position = null, ?int $total = null): string
    {
        $riName = trim($riName);
        if ($position !== null && $total !== null && $total > 1 && $position >= 1 && $position <= $total) {
            return "RI ({$position}) : {$riName}";
        }

        return 'RI : '.$riName;
    }

    /**
     * Bangun file cek import dari template master.
     * Sheet cek by karton dikosongkan (hanya header link ke cek import);
     * item karton hanya diisi di buildFilled (aksi cek import terisi).
     *
     * @param  array<int, array{code: string, name: string, qty: float|int}>  $items
     */
    public static function build(string $poName, string $riName, string $vendorName, string $vendorAddress, array $items, ?int $riPosition = null, ?int $riTotal = null): string
    {
        $templatePath = public_path('master/import/cek_import.xlsx');
        $spreadsheet = IOFactory::load($templatePath);

        $importSheet = $spreadsheet->getSheet(0);
        $kartonSheet = self::kartonSheet($spreadsheet) ?? $spreadsheet->getSheet(1);

        $importSheet->setCellValue('A5', 'PO : '.trim($poName));
        $importSheet->setCellValue('E5', self::riLabel($riName, $riPosition, $riTotal));
        $importSheet->setCellValue('C9', ': '.self::dash($vendorName));
        $importSheet->setCellValue('C10', ': '.self::dash($vendorAddress));

        $count = count($items);
        $capacity = self::END_ROW - self::START_ROW + 1;

        if ($count > $capacity) {
            $baseStyle = $importSheet->getStyle('A'.self::START_ROW.':F'.self::START_ROW);
            $importSheet->insertNewRowBefore(self::END_ROW + 1, $count - $capacity);
            $importSheet->duplicateStyle($baseStyle, 'A'.self::START_ROW.':F'.(self::END_ROW + $count - $capacity));
        }

        foreach (array_values($items) as $i => $item) {
            $row = self::START_ROW + $i;
            $importSheet->setCellValue("A{$row}", $i + 1);
            $importSheet->getCell("B{$row}")->setValueExplicit((string) ($item['code'] ?? ''), DataType::TYPE_STRING);
            $importSheet->getCell("C{$row}")->setValueExplicit((string) ($item['name'] ?? ''), DataType::TYPE_STRING);
            $importSheet->setCellValue("D{$row}", $item['qty'] ?? null);
            $importSheet->setCellValue("E{$row}", null);
            $importSheet->setCellValue("F{$row}", null);
        }

        self::copyKartonHeader($importSheet, $kartonSheet);

        // Cek import biasa: sheet cek by karton dikosongkan untuk diisi manual.
        // Hanya header yang disalin sebagai value dari sheet cek import;
        // baris item A-E dibiarkan kosong.
        // Yang terisi hanya di aksi cek import terisi (buildFilled).
        $kartonStart = 13;
        $kartonEnd = 38;
        foreach (range($kartonStart, $kartonEnd) as $row) {
            foreach (['A', 'B', 'C', 'D', 'E'] as $col) {
                $kartonSheet->setCellValue("{$col}{$row}", null);
            }
        }

        $filename = self::filename($poName, $vendorName);
        $outputPath = storage_path('app/temp/'.$filename);
        if (! file_exists(dirname($outputPath))) {
            mkdir(dirname($outputPath), 0775, true);
        }

        // Pastikan tidak ada sisa formula template (mis. lot/sn A6/D6).
        self::flattenFormulas($spreadsheet);

        (new Xlsx($spreadsheet))->save($outputPath);
        $spreadsheet->disconnectWorksheets();

        return $outputPath;
    }

    /**
     * Bangun file cek import TERISI dari template master (aksi RI).
     * - Sheet cek import: D = demand, E = datang (qty done), F kosong.
     * - Catatan: note_to_wh hanya di area Catatan sheet cek import.
     * - Sheet lot & sn: tiap produk punya satu blok di KEDUA sheet;
     *   gudang memilah pakai blok lot atau blok SN.
     *
     * @param  array<int, array{code: string, name: string, demand: float|int, done: float|int}>  $items
     * @param  array<int, array{name: string, lines: array<int, array{lot: string, qty: float|int}>}>  $lotGroups
     * @param  array<int, array{name: string, serials: array<int, string>}>  $snGroups
     */
    public static function buildFilled(
        string $poName,
        string $riName,
        string $vendorName,
        string $vendorAddress,
        string $noteWh,
        array $items,
        array $lotGroups,
        array $snGroups,
        ?int $riPosition = null,
        ?int $riTotal = null,
    ): string {
        $templatePath = public_path('master/import/cek_import.xlsx');
        $spreadsheet = IOFactory::load($templatePath);

        $importSheet = $spreadsheet->getSheet(0);
        $kartonSheet = self::kartonSheet($spreadsheet) ?? $spreadsheet->getSheet(1);

        $importSheet->setCellValue('A5', 'PO : '.trim($poName));
        $importSheet->setCellValue('E5', self::riLabel($riName, $riPosition, $riTotal));
        $importSheet->setCellValue('C9', ': '.self::dash($vendorName));
        $importSheet->setCellValue('C10', ': '.self::dash($vendorAddress));

        $poLabel = 'PO : '.trim($poName);
        $riLabel = self::riLabel($riName, $riPosition, $riTotal);
        self::copyKartonHeader($importSheet, $kartonSheet);

        $count = count($items);
        $capacity = self::END_ROW - self::START_ROW + 1;

        if ($count > $capacity) {
            $baseStyle = $importSheet->getStyle('A'.self::START_ROW.':F'.self::START_ROW);
            $importSheet->insertNewRowBefore(self::END_ROW + 1, $count - $capacity);
            $importSheet->duplicateStyle($baseStyle, 'A'.self::START_ROW.':F'.(self::END_ROW + $count - $capacity));
        }

        foreach (array_values($items) as $i => $item) {
            $row = self::START_ROW + $i;
            $importSheet->setCellValue("A{$row}", $i + 1);
            $importSheet->getCell("B{$row}")->setValueExplicit((string) ($item['code'] ?? ''), DataType::TYPE_STRING);
            $importSheet->getCell("C{$row}")->setValueExplicit((string) ($item['name'] ?? ''), DataType::TYPE_STRING);
            $importSheet->setCellValue("D{$row}", $item['demand'] ?? $item['qty'] ?? null);
            $importSheet->setCellValue("E{$row}", $item['done'] ?? null);
            $importSheet->setCellValue("F{$row}", null);
        }

        // Sheet pengecekan by karton: No | Kode | Nama | QTY datang | Keterangan.
        $kartonStart = 13;
        $kartonEnd = 38;
        $kartonCapacity = $kartonEnd - $kartonStart + 1;
        if ($count > $kartonCapacity) {
            $baseStyle = $kartonSheet->getStyle("A{$kartonStart}:E{$kartonStart}");
            $kartonSheet->insertNewRowBefore($kartonEnd + 1, $count - $kartonCapacity);
            $kartonSheet->duplicateStyle($baseStyle, "A{$kartonStart}:E".($kartonEnd + $count - $kartonCapacity));
        }
        foreach (array_values($items) as $i => $item) {
            $row = $kartonStart + $i;
            // QTY karton = qty datang sebagai value; kode/nama disalin sebagai
            // value (bukan formula) agar bisa dicopas ke workbook lain.
            $kartonSheet->setCellValue("A{$row}", $i + 1);
            $kartonSheet->getCell("B{$row}")->setValueExplicit((string) ($item['code'] ?? ''), DataType::TYPE_STRING);
            $kartonSheet->getCell("C{$row}")->setValueExplicit((string) ($item['name'] ?? ''), DataType::TYPE_STRING);
            $kartonSheet->setCellValue("D{$row}", $item['done'] ?? $item['qty'] ?? null);
            // Keterangan dikosongkan untuk diisi manual.
            $kartonSheet->setCellValue("E{$row}", null);
        }

        $note = trim($noteWh);
        if ($note !== '' && strtolower($note) !== '-' && strtolower($note) !== 'false') {
            // Area Catatan (A40 merged A40:F40) — hanya di sheet cek import.
            $importSheet->setCellValue('A40', $note);
        }

        self::fillLotSheet($spreadsheet, $lotGroups, $poLabel, $riLabel);
        self::fillSnSheet($spreadsheet, $snGroups, $poLabel, $riLabel);

        // File terisi hanya berisi 4 sheet: cek import, cek by karton, lot, sn.
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            if (in_array(trim((string) $sheet->getTitle()), ['lot3', 'sn3'], true)) {
                $spreadsheet->removeSheetByIndex($spreadsheet->getIndex($sheet));
            }
        }

        // Pastikan tidak ada formula tersisa agar bisa dicopas ke workbook lain.
        self::flattenFormulas($spreadsheet);

        $filename = self::filenameFilled($poName, $vendorName, $riName);
        $outputPath = storage_path('app/temp/'.$filename);
        if (! file_exists(dirname($outputPath))) {
            mkdir(dirname($outputPath), 0775, true);
        }

        (new Xlsx($spreadsheet))->save($outputPath);
        $spreadsheet->disconnectWorksheets();

        return $outputPath;
    }

    public static function filenameFilled(string $poName, string $vendorName, string $riName): string
    {
        $sanitize = function (string $v): string {
            $v = (string) preg_replace('/[\x00-\x1f\/\\\\:*?"<>|]+/', '_', $v);
            $v = trim((string) preg_replace('/\s+/', ' ', $v));

            return trim($v, ' .');
        };

        $po = $sanitize($poName) !== '' ? $sanitize($poName) : '-';
        $vendor = $sanitize($vendorName) !== '' ? $sanitize($vendorName) : '-';
        $ri = $sanitize($riName) !== '' ? $sanitize($riName) : '-';

        return "{$po} - ({$vendor}) - {$ri} - TERISI.xlsx";
    }

    /**
     * Kelompokkan move lines RI per produk. Tiap produk dapat satu blok
     * di sheet lot MAUPUN sheet sn; gudang yang memilah pakai yang mana.
     *
     * @param  array<int, array>  $moveLines  stock.move.line detail
     * @return array<int, array{name: string, lines: array<int, array{lot: string, qty: float|int}>}>
     */
    public static function productBlocks(array $moveLines): array
    {
        $byProduct = [];
        foreach ($moveLines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $pid = is_array($line['product_id'] ?? null) ? (int) ($line['product_id'][0] ?? 0) : 0;
            $key = $pid !== 0 ? "p{$pid}" : 'p0_'.count($byProduct);
            if (! isset($byProduct[$key])) {
                $byProduct[$key] = ['product_id' => $line['product_id'] ?? null, 'lines' => []];
            }
            $byProduct[$key]['lines'][] = $line;
        }

        $blocks = [];
        foreach ($byProduct as $group) {
            $active = array_values(array_filter($group['lines'], function ($l) {
                return (float) ($l['qty_done'] ?? 0) > 0;
            }));
            if ($active === []) {
                continue;
            }
            $label = self::productLabel($group['product_id']);
            if ($label === '') {
                $label = trim((string) ($active[0]['name'] ?? ''));
            }
            $blocks[] = [
                'name' => $label,
                'lines' => array_values(array_map(
                    fn ($l) => ['lot' => self::lotLabel($l), 'qty' => $l['qty_done'] ?? 0],
                    $active
                )),
            ];
        }

        return $blocks;
    }

    /**
     * Bangun grup SN dari blok produk: tiap lot diulang sebanyak qty-nya
     * agar di sheet SN tertulis ke bawah (SN A qty 3 → 3 baris A).
     * Lot punya kolom Qty, SN tidak — jadi qty diwujudkan sebagai banyak baris.
     *
     * @param  array<int, array{name: string, lines: array<int, array{lot: string, qty: float|int}>}>  $blocks
     * @return array<int, array{name: string, serials: array<int, string>}>
     */
    public static function snGroups(array $blocks): array
    {
        $groups = [];
        foreach ($blocks as $block) {
            if (! is_array($block)) {
                continue;
            }
            $serials = [];
            foreach ((array) ($block['lines'] ?? []) as $line) {
                if (! is_array($line)) {
                    continue;
                }
                $qty = (int) ($line['qty'] ?? 1);
                if ($qty < 1) {
                    $qty = 1;
                }
                $lot = (string) ($line['lot'] ?? '');
                for ($i = 0; $i < $qty; $i++) {
                    $serials[] = $lot;
                }
            }
            $groups[] = ['name' => (string) ($block['name'] ?? ''), 'serials' => $serials];
        }

        return $groups;
    }

    /**
     * Label "Lot / Ed" untuk satu move line: "LOT" atau "LOT/YYYY.MM.DD".
     */
    public static function lotLabel(mixed $line): string
    {
        if (! is_array($line)) {
            return '';
        }
        $raw = '';
        if (is_array($line['lot_id'] ?? null)) {
            $raw = (string) ($line['lot_id'][1] ?? '');
        }
        if (trim($raw) === '') {
            $raw = (string) ($line['lot_name'] ?? '');
        }
        $lot = rtrim(trim($raw), '.,');
        $exp = (string) ($line['expired_date'] ?? '');
        if (trim($exp) === '' || strtolower(trim($exp)) === 'false') {
            $exp = (string) ($line['expired_date_do'] ?? '');
        }
        $ed = '';
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', trim($exp), $m)) {
            $ed = "{$m[1]}.{$m[2]}.{$m[3]}";
        }
        if ($lot === '') {
            return $ed;
        }

        return $ed !== '' ? "{$lot}/{$ed}" : $lot;
    }

    public static function filename(string $poName, string $vendorName): string
    {
        $sanitize = function (string $v): string {
            $v = (string) preg_replace('/[\x00-\x1f\/\\\\:*?"<>|]+/', '_', $v);
            $v = trim((string) preg_replace('/\s+/', ' ', $v));

            return trim($v, ' .');
        };

        $po = $sanitize($poName);
        $vendor = $sanitize($vendorName);

        return ($po !== '' ? $po : '-').' - ('.($vendor !== '' ? $vendor : '-').').xlsx';
    }

    /**
     * Label penuh produk Odoo "[KODE] Nama Barang" tanpa di-parse.
     * Dipakai untuk kolom Nama Barang di cek import.
     */
    public static function productLabel(mixed $productId): string
    {
        $label = is_array($productId) ? ($productId[1] ?? '') : (string) $productId;

        return trim((string) $label);
    }

    /**
     * Pecah label Odoo "[KODE] Nama Barang" menjadi [kode, nama].
     * Dipakai untuk kolom Kode Barang di cek import.
     *
     * @return array{0: string, 1: string}
     */
    public static function splitProduct(mixed $productId): array
    {
        $label = is_array($productId) ? ($productId[1] ?? '') : (string) $productId;
        if (preg_match('/\[(.*?)\]\s*(.*)/', (string) $label, $m)) {
            return [trim($m[1]), trim($m[2])];
        }

        return ['', trim((string) $label)];
    }

    /**
     * Susun alamat vendor dari partner_detail Odoo; '-' bila kosong/false.
     */
    public static function composeAddress(?array $partner): string
    {
        if (! $partner) {
            return '-';
        }
        $parts = [];
        foreach (['street', 'street2', 'city', 'zip'] as $key) {
            $v = trim((string) ($partner[$key] ?? ''));
            if ($v !== '' && strtolower($v) !== 'false') {
                $parts[] = $v;
            }
        }
        foreach (['state_id', 'country_id'] as $key) {
            $v = $partner[$key] ?? null;
            $name = is_array($v) ? ($v[1] ?? '') : $v;
            $name = trim((string) $name);
            if ($name !== '' && strtolower($name) !== 'false') {
                $parts[] = $name;
            }
        }

        return $parts === [] ? '-' : implode(', ', $parts);
    }

    public static function vendorName(?array $partnerDetail, mixed $partnerId): string
    {
        $name = trim((string) ($partnerDetail['display_name'] ?? $partnerDetail['name'] ?? ''));
        if ($name !== '' && strtolower($name) !== 'false') {
            return $name;
        }
        $fallback = is_array($partnerId) ? ($partnerId[1] ?? '') : $partnerId;

        return trim((string) $fallback) !== '' ? trim((string) $fallback) : '-';
    }

    private static function kartonSheet(Spreadsheet $spreadsheet): ?Worksheet
    {
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            if (trim((string) $sheet->getTitle()) === 'cek by karton') {
                return $sheet;
            }
        }

        return null;
    }

    /**
     * Header karton (PO, RI, nomor, tanggal, vendor, alamat, koli, tgl cek)
     * disalin sebagai value dari sheet cek import (bukan formula) agar
     * bisa dicopas ke workbook lain tanpa tautan antar-sheet.
     */
    private static function copyKartonHeader(Worksheet $importSheet, Worksheet $kartonSheet): void
    {
        $kartonSheet->setCellValue('A5', $importSheet->getCell('A5')->getValue());
        $kartonSheet->setCellValue('E5', $importSheet->getCell('E5')->getValue());
        $kartonSheet->setCellValue('C7', $importSheet->getCell('C7')->getValue());
        $kartonSheet->setCellValue('C8', $importSheet->getCell('C8')->getValue());
        $kartonSheet->setCellValue('C9', $importSheet->getCell('C9')->getValue());
        $kartonSheet->setCellValue('C10', $importSheet->getCell('C10')->getValue());
        $kartonSheet->setCellValue('C11', $importSheet->getCell('C11')->getValue());
        $kartonSheet->setCellValue('E11', $importSheet->getCell('F12')->getValue());
    }

    /**
     * Ubah semua sisa formula ("=...") menjadi value hasil kalkulasi agar
     * file hasil download tidak membawa tautan antar-sheet/workbook.
     */
    private static function flattenFormulas(Spreadsheet $spreadsheet): void
    {
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            foreach ($sheet->getCoordinates(false) as $coord) {
                $cell = $sheet->getCell($coord);
                $value = $cell->getValue();
                if (! is_string($value) || ! str_starts_with($value, '=')) {
                    continue;
                }
                try {
                    $calculated = $cell->getCalculatedValue();
                } catch (\Throwable) {
                    $calculated = null;
                }
                if (is_string($calculated) && str_starts_with($calculated, '=')) {
                    $calculated = null;
                }
                $cell->setValue($calculated);
            }
        }
    }

    /**
     * Ambil logo blok pertama sebagai file temp (path zip:// bawaan reader
     * tidak bisa dibaca langsung di Windows, jadi diekstrak dulu).
     *
     * @return null|array{path: string, logo: Drawing}
     */
    private static function blockLogoPath(Worksheet $sheet): ?array
    {
        foreach ($sheet->getDrawingCollection() as $drawing) {
            if (! $drawing instanceof Drawing) {
                continue;
            }
            $raw = (string) $drawing->getPath();
            if (! str_starts_with($raw, 'zip://')) {
                if (is_file($raw)) {
                    return ['path' => $raw, 'logo' => $drawing];
                }

                continue;
            }
            $inner = substr($raw, strlen('zip://'));
            $hashPos = strrpos($inner, '#');
            if ($hashPos === false) {
                continue;
            }
            $zip = new \ZipArchive;
            if ($zip->open(substr($inner, 0, $hashPos)) !== true) {
                continue;
            }
            $data = $zip->getFromName(substr($inner, $hashPos + 1));
            $zip->close();
            if ($data === false) {
                continue;
            }
            $ext = pathinfo($inner, PATHINFO_EXTENSION);
            $tmp = tempnam(sys_get_temp_dir(), 'ceklogo');
            if ($tmp === false) {
                continue;
            }
            $tmpPath = $tmp.'.'.($ext !== '' ? $ext : 'png');
            if (file_put_contents($tmpPath, $data) === false) {
                continue;
            }

            return ['path' => $tmpPath, 'logo' => $drawing];
        }

        return null;
    }

    private static function copyLogo(?array $logo, Worksheet $sheet, int $logoRow): void
    {
        if (! $logo) {
            return;
        }
        /** @var Drawing $source */
        $source = $logo['logo'];
        $copy = new Drawing;
        $copy->setPath($logo['path']);
        $copy->setCoordinates("A{$logoRow}");
        $copy->setOffsetX($source->getOffsetX());
        $copy->setOffsetY($source->getOffsetY());
        $copy->setWidth($source->getWidth());
        $copy->setHeight($source->getHeight());
        $copy->setWorksheet($sheet);
    }

    private static function lotSheet(Spreadsheet $spreadsheet): ?Worksheet
    {
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            if (trim((string) $sheet->getTitle()) === 'lot') {
                return $sheet;
            }
        }

        return null;
    }

    private static function snSheet(Spreadsheet $spreadsheet): ?Worksheet
    {
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            if (trim((string) $sheet->getTitle()) === 'sn') {
                return $sheet;
            }
        }

        return null;
    }

    /**
     * @param  array<int, array{name: string, lines: array<int, array{lot: string, qty: float|int}>}>  $lotGroups
     */
    private static function fillLotSheet(Spreadsheet $spreadsheet, array $lotGroups, string $poLabel = '', string $riLabel = ''): void
    {
        $sheet = self::lotSheet($spreadsheet);
        if (! $sheet || $lotGroups === []) {
            return;
        }

        if ($poLabel !== '') {
            $sheet->setCellValue('D6', $poLabel);
        }
        if ($riLabel !== '') {
            $sheet->setCellValue('A6', $riLabel);
        }
        $lotDateLabel = $sheet->getCell('F6')->getValue();
        if (is_string($lotDateLabel) && str_starts_with($lotDateLabel, '=')) {
            $lotDateLabel = 'Tgl  :  ';
        }

        $lotGroups = array_values($lotGroups);
        // Kapasitas blok pertama: baris data 9..47, footer di 48.
        $firstCapacity = 39;
        $first = $lotGroups[0];
        // Nama item digabung satu sel: " Nama Item : XXX".
        $sheet->setCellValue('A5', ' Nama Item : '.(string) ($first['name'] ?? ''));
        $sheet->setCellValue('B5', null);

        $firstLines = array_values($first['lines'] ?? []);
        // Blok minimal 5 baris; template 39 baris hanya contoh — pangkas kelebihannya.
        $rows = max(5, count($firstLines));
        $firstCapacity = 39;
        if (count($firstLines) > $firstCapacity) {
            $extra = count($firstLines) - $firstCapacity;
            $sheet->insertNewRowBefore(48, $extra);
            $sheet->duplicateStyle($sheet->getStyle('A9:F9'), 'A9:F'.(47 + $extra));
        } elseif ($rows < $firstCapacity) {
            $sheet->removeRow(9 + $rows, $firstCapacity - $rows);
        }
        $dataEnd = 9 + count($firstLines) - 1;
        $running = 0;
        foreach ($firstLines as $i => $line) {
            $row = 9 + $i;
            $sheet->setCellValue("A{$row}", $i + 1);
            $sheet->setCellValue("B{$row}", null);
            $sheet->getCell("C{$row}")->setValueExplicit((string) ($line['lot'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValue("D{$row}", $line['qty'] ?? null);
            // Sub Total = jumlah Qty dari atas sampai baris ini (running total per item).
            $running += (float) ($line['qty'] ?? 0);
            $sheet->setCellValue("E{$row}", $running);
            $sheet->setCellValue("F{$row}", null);
        }
        // Tutup border tabel blok pertama: row terakhir bottom thin.
        self::fixLotBlockBorders($sheet, 9, $rows);

        // Jarak antar blok mengikuti pola lot3: footer, logo, 2 baris kosong, judul.
        $logo = self::blockLogoPath($sheet);
        $cursor = 9 + max($rows, count($firstLines)) + 4;

        foreach (array_slice($lotGroups, 1) as $group) {
            $lines = array_values($group['lines'] ?? []);
            // Minimal 5 baris data per blok; tanpa batas maksimal.
            $rows = max(5, count($lines));
            $titleRow = $cursor;
            $namaRow = $cursor + 1;
            $refRow = $cursor + 2;
            $headerRow = $cursor + 4;
            $firstData = $cursor + 5;

            $sheet->setCellValue("A{$titleRow}", ' PENCATATAN  LOT / ED');
            $sheet->duplicateStyle($sheet->getStyle('A4'), "A{$titleRow}");
            $sheet->getRowDimension($titleRow)->setRowHeight(21);

            $sheet->setCellValue("A{$namaRow}", ' Nama Item : '.(string) ($group['name'] ?? ''));
            $sheet->duplicateStyle($sheet->getStyle('A5'), "A{$namaRow}");
            $sheet->setCellValue("B{$namaRow}", null);
            $sheet->getRowDimension($namaRow)->setRowHeight(17.25);

            $sheet->setCellValue("A{$refRow}", $riLabel !== '' ? $riLabel : $sheet->getCell('A6')->getValue());
            $sheet->setCellValue("D{$refRow}", $poLabel !== '' ? $poLabel : $sheet->getCell('D6')->getValue());
            // Tgl blok lanjutan disalin sebagai value (bukan =F6).
            $sheet->setCellValue("F{$refRow}", $lotDateLabel);
            $sheet->duplicateStyle($sheet->getStyle('A6'), "A{$refRow}");
            $sheet->duplicateStyle($sheet->getStyle('D6'), "D{$refRow}");
            $sheet->duplicateStyle($sheet->getStyle('F6'), "F{$refRow}");

            $sheet->getRowDimension($cursor + 3)->setRowHeight(6.75);

            foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $col) {
                $sheet->setCellValue("{$col}{$headerRow}", $sheet->getCell("{$col}8")->getValue());
            }
            $sheet->duplicateStyle($sheet->getStyle('A8:F8'), "A{$headerRow}:F{$headerRow}");
            $sheet->getRowDimension($headerRow)->setRowHeight(30);

            $running = 0;
            foreach ($lines as $i => $line) {
                $row = $firstData + $i;
                $sheet->duplicateStyle($sheet->getStyle('A9:F9'), "A{$row}:F{$row}");
                $sheet->getRowDimension($row)->setRowHeight(18);
                $sheet->setCellValue("A{$row}", $i + 1);
                $sheet->setCellValue("B{$row}", null);
                $sheet->getCell("C{$row}")->setValueExplicit((string) ($line['lot'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValue("D{$row}", $line['qty'] ?? null);
                // Sub Total = jumlah Qty dari atas blok ini sampai baris ini.
                $running += (float) ($line['qty'] ?? 0);
                $sheet->setCellValue("E{$row}", $running);
                $sheet->setCellValue("F{$row}", null);
            }

            // Baris cadangan sampai minimal 5 (kosong; nomor hanya 1..qty).
            for ($r = count($lines); $r < $rows; $r++) {
                $row = $firstData + $r;
                $sheet->duplicateStyle($sheet->getStyle('A9:F9'), "A{$row}:F{$row}");
                $sheet->getRowDimension($row)->setRowHeight(18);
                $sheet->setCellValue("E{$row}", null);
            }
            // Tutup border tabel tiap blok: row terakhir bottom thin.
            self::fixLotBlockBorders($sheet, $firstData, $rows);

            $footerRow = $firstData + $rows;
            $sheet->setCellValue("F{$footerRow}", 'FORM/WH/005/20.2');
            $sheet->duplicateStyle($sheet->getStyle('F48'), "F{$footerRow}");
            $sheet->getRowDimension($footerRow)->setRowHeight(16.5);

            self::copyLogo($logo, $sheet, $titleRow - 3);

            $cursor = $footerRow + 4;
            // $dataEnd tidak dipakai lagi setelah blok pertama.
            unset($dataEnd);
        }
    }

    /**
     * @param  array<int, array{name: string, serials: array<int, string>}>  $snGroups
     */
    private static function fillSnSheet(Spreadsheet $spreadsheet, array $snGroups, string $poLabel = '', string $riLabel = ''): void
    {
        $sheet = self::snSheet($spreadsheet);
        if (! $sheet || $snGroups === []) {
            return;
        }

        if ($poLabel !== '') {
            $sheet->setCellValue('D6', $poLabel);
        }
        if ($riLabel !== '') {
            $sheet->setCellValue('A6', $riLabel);
        }
        $snDateLabel = $sheet->getCell('G6')->getValue();
        if (is_string($snDateLabel) && str_starts_with($snDateLabel, '=')) {
            $snDateLabel = 'Tgl  :  ';
        }

        $snGroups = array_values($snGroups);
        // Satu blok SN maksimal 68 serial (34 baris x 2 kolom = 1 lembar).
        // Serial ke-69+ menjadi blok baru dengan nomor mulai dari 1 lagi.
        $chunks = [];
        foreach ($snGroups as $group) {
            $parts = array_chunk(array_values($group['serials'] ?? []), 68);
            if ($parts === []) {
                $parts = [[]];
            }
            foreach ($parts as $part) {
                $chunks[] = ['name' => (string) ($group['name'] ?? ''), 'serials' => $part];
            }
        }
        if ($chunks === []) {
            return;
        }

        // Blok pertama: maksimal 34 baris x 2 kolom = 68 (1 lembar),
        // minimal 5 baris. Template 34 baris hanya contoh — pangkas kelebihannya.
        $first = $chunks[0];
        $serials = array_values($first['serials'] ?? []);
        $sheet->setCellValue('A5', 'Nama Item : '.(string) ($first['name'] ?? ''));
        $sheet->setCellValue('B5', null);

        $rows = max(5, (int) ceil(count($serials) / 2));
        if ($rows < 34) {
            $sheet->removeRow(9 + $rows, 34 - $rows);
        }
        for ($r = 0; $r < $rows; $r++) {
            $row = 9 + $r;
            $sheet->getRowDimension($row)->setRowHeight(20.25);
            $left = $serials[$r] ?? null;
            $right = $serials[$r + $rows] ?? null;
            // Nomor hanya untuk baris yang ada isinya.
            $sheet->setCellValue("A{$row}", $left !== null && $left !== '' ? $r + 1 : null);
            $sheet->setCellValue("C{$row}", null);
            if ($left !== null && $left !== '') {
                $sheet->getCell("C{$row}")->setValueExplicit((string) $left, DataType::TYPE_STRING);
            }
            $sheet->setCellValue("B{$row}", null);
            $sheet->setCellValue("F{$row}", null);
            $sheet->setCellValue("E{$row}", $right !== null && $right !== '' ? $r + 1 + $rows : null);
            $sheet->setCellValue("G{$row}", null);
            if ($right !== null && $right !== '') {
                $sheet->getCell("G{$row}")->setValueExplicit((string) $right, DataType::TYPE_STRING);
            }
        }
        // Tutup border tabel blok pertama: row terakhir bottom thin.
        self::fixSnBlockBorders($sheet, 9, $rows);

        // getHighestRow() basi setelah removeRow (versi terpasang tetap
        // mengembalikan baris tertinggi template), jadi hitung manual:
        // footer blok pertama selalu di 9 + $rows.
        // Jarak antar blok mengikuti pola sn3: footer, logo, 2 baris kosong, judul.
        $logo = self::blockLogoPath($sheet);
        $cursor = 9 + $rows + 4;

        foreach (array_slice($chunks, 1) as $group) {
            $serials = array_values($group['serials'] ?? []);
            // Minimal 5 baris, maksimal 68 (34 baris x 2 kolom) per blok.
            $rows = max(5, (int) ceil(count($serials) / 2));

            $titleRow = $cursor;
            $namaRow = $cursor + 1;
            $refRow = $cursor + 2;
            $headerRow = $cursor + 4;
            $firstData = $cursor + 5;

            $sheet->setCellValue("A{$titleRow}", 'PENCATATAN SN ');
            $sheet->duplicateStyle($sheet->getStyle('A4'), "A{$titleRow}");
            $sheet->getRowDimension($titleRow)->setRowHeight(18.75);

            $sheet->setCellValue("A{$namaRow}", 'Nama Item : '.(string) ($group['name'] ?? ''));
            $sheet->duplicateStyle($sheet->getStyle('A5'), "A{$namaRow}");
            $sheet->setCellValue("B{$namaRow}", null);
            $sheet->getRowDimension($namaRow)->setRowHeight(18.75);

            $sheet->setCellValue("A{$refRow}", $riLabel !== '' ? $riLabel : $sheet->getCell('A6')->getValue());
            $sheet->setCellValue("D{$refRow}", $poLabel !== '' ? $poLabel : $sheet->getCell('D6')->getValue());
            // Tgl blok lanjutan disalin sebagai value (bukan =G6).
            $sheet->setCellValue("G{$refRow}", $snDateLabel);
            $sheet->duplicateStyle($sheet->getStyle('A6'), "A{$refRow}");
            $sheet->duplicateStyle($sheet->getStyle('D6'), "D{$refRow}");

            $sheet->getRowDimension($cursor + 3)->setRowHeight(6.75);

            foreach (['A', 'B', 'C', 'E', 'F', 'G'] as $col) {
                $sheet->setCellValue("{$col}{$headerRow}", $sheet->getCell("{$col}8")->getValue());
            }
            $sheet->duplicateStyle($sheet->getStyle('A8:G8'), "A{$headerRow}:G{$headerRow}");
            $sheet->getRowDimension($headerRow)->setRowHeight(30);

            for ($r = 0; $r < $rows; $r++) {
                $row = $firstData + $r;
                $sheet->duplicateStyle($sheet->getStyle('A9:G9'), "A{$row}:G{$row}");
                $sheet->getRowDimension($row)->setRowHeight(20.25);
                $left = $serials[$r] ?? null;
                $right = $serials[$r + $rows] ?? null;
                // Nomor hanya untuk baris yang ada isinya.
                $sheet->setCellValue("A{$row}", $left !== null && $left !== '' ? $r + 1 : null);
                $rightNo = $r + 1 + $rows;
                $sheet->setCellValue("E{$row}", $right !== null && $right !== '' && $rightNo <= count($serials) ? $rightNo : null);
                $sheet->setCellValue("B{$row}", null);
                $sheet->setCellValue("F{$row}", null);
                if ($left !== null && $left !== '') {
                    $sheet->getCell("C{$row}")->setValueExplicit((string) $left, DataType::TYPE_STRING);
                }
                if ($right !== null && $right !== '') {
                    $sheet->getCell("G{$row}")->setValueExplicit((string) $right, DataType::TYPE_STRING);
                }
            }
            // Tutup border tabel tiap blok: row terakhir bottom thin.
            self::fixSnBlockBorders($sheet, $firstData, $rows);

            $footerRow = $firstData + $rows;
            $sheet->setCellValue("G{$footerRow}", 'FORM/WH/005/20.1');
            $sheet->duplicateStyle($sheet->getStyle('G43'), "G{$footerRow}");

            self::copyLogo($logo, $sheet, $titleRow - 3);

            $cursor = $footerRow + 4;
        }
    }

    /**
     * Tutup border tabel LOT per blok: row pertama top thin, row terakhir
     * bottom thin, sisanya hair — agar tiap blok terlihat seperti tabel utuh.
     */
    private static function fixLotBlockBorders(Worksheet $sheet, int $firstData, int $rows): void
    {
        for ($k = 0; $k < $rows; $k++) {
            $row = $firstData + $k;
            $top = $k === 0 ? Border::BORDER_THIN : Border::BORDER_HAIR;
            $bottom = $k === $rows - 1 ? Border::BORDER_THIN : Border::BORDER_HAIR;
            foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $col) {
                $borders = $sheet->getStyle("{$col}{$row}")->getBorders();
                $borders->getTop()->setBorderStyle($top);
                $borders->getBottom()->setBorderStyle($bottom);
            }
        }
    }

    /**
     * Tutup border tabel SN per blok: row terakhir bottom thin.
     * Mengikuti pola template (top thin semua baris, E selalu thin).
     */
    private static function fixSnBlockBorders(Worksheet $sheet, int $firstData, int $rows): void
    {
        for ($k = 0; $k < $rows; $k++) {
            $row = $firstData + $k;
            $isLast = $k === $rows - 1;
            foreach (['A', 'B', 'C', 'E', 'F', 'G'] as $col) {
                $borders = $sheet->getStyle("{$col}{$row}")->getBorders();
                $borders->getTop()->setBorderStyle(Border::BORDER_THIN);
                if ($col === 'E') {
                    $borders->getBottom()->setBorderStyle(Border::BORDER_THIN);
                } else {
                    $borders->getBottom()->setBorderStyle($isLast ? Border::BORDER_THIN : Border::BORDER_HAIR);
                }
            }
        }
    }

    private static function dash(string $value): string
    {
        $value = trim($value);

        return $value !== '' && strtolower($value) !== 'false' ? $value : '-';
    }
}
