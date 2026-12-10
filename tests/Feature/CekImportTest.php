<?php

namespace Tests\Feature;

use App\Services\Import\CekImportService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class CekImportTest extends TestCase
{
    public function test_build_fills_headers_and_items_on_both_sheets(): void
    {
        $items = [
            ['code' => 'KODE1', 'name' => 'Barang Satu', 'qty' => 10],
            ['code' => 'KODE2', 'name' => 'Barang Dua', 'qty' => 25],
        ];

        $path = CekImportService::build('PO01617', 'CENT/IN/02573', 'OTH Others', 'Jl. Contoh No. 1', $items);

        try {
            $this->assertFileExists($path);

            $wb = IOFactory::load($path);
            $import = $wb->getSheet(0);
            $this->assertSame('PO : PO01617', $import->getCell('A5')->getValue());
            $this->assertSame('RI : CENT/IN/02573', $import->getCell('E5')->getValue());
            $this->assertSame(': OTH Others', $import->getCell('C9')->getValue());
            $this->assertSame(': Jl. Contoh No. 1', $import->getCell('C10')->getValue());

            $this->assertSame(1, $import->getCell('A15')->getValue());
            $this->assertSame('KODE1', $import->getCell('B15')->getValue());
            $this->assertSame('Barang Satu', $import->getCell('C15')->getValue());
            $this->assertEquals(10, $import->getCell('D15')->getValue());
            $this->assertSame(2, $import->getCell('A16')->getValue());
            $this->assertSame('KODE2', $import->getCell('B16')->getValue());

            $karton = null;
            foreach ($wb->getAllSheets() as $sheet) {
                if (trim($sheet->getTitle()) === 'cek by karton') {
                    $karton = $sheet;
                    break;
                }
            }
            $this->assertNotNull($karton);
            // Header karton disalin sebagai value dari sheet cek import (bukan formula).
            $this->assertSame('PO : PO01617', $karton->getCell('A5')->getValue());
            $this->assertSame('RI : CENT/IN/02573', $karton->getCell('E5')->getValue());
            // Header karton mengikuti sheet cek import (input sekali saja).
            $this->assertSame($import->getCell('C7')->getValue(), $karton->getCell('C7')->getValue());
            $this->assertSame($import->getCell('C8')->getValue(), $karton->getCell('C8')->getValue());
            $this->assertSame($import->getCell('C9')->getValue(), $karton->getCell('C9')->getValue());
            $this->assertSame($import->getCell('C10')->getValue(), $karton->getCell('C10')->getValue());
            $this->assertSame($import->getCell('C11')->getValue(), $karton->getCell('C11')->getValue());
            $this->assertSame($import->getCell('F12')->getValue(), $karton->getCell('E11')->getValue());
            $this->assertSame('PO : PO01617', $karton->getCell('A5')->getCalculatedValue());
            $this->assertSame('RI : CENT/IN/02573', $karton->getCell('E5')->getCalculatedValue());
            $this->assertSame(': OTH Others', $karton->getCell('C9')->getCalculatedValue());
            // Cek import biasa: baris item karton dikosongkan (karton 13 ↔ import 15).
            $this->assertNull($karton->getCell('A13')->getValue());
            $this->assertNull($karton->getCell('B13')->getValue());
            $this->assertNull($karton->getCell('C13')->getValue());
            $this->assertNull($karton->getCell('D13')->getValue());
            $this->assertNull($karton->getCell('E13')->getValue());
            // Tidak ada formula tersisa di semua sheet (aman dicopas ke workbook lain).
            foreach ($wb->getAllSheets() as $sheet) {
                foreach ($sheet->getCoordinates(false) as $coord) {
                    $v = $sheet->getCell($coord)->getValue();
                    if (is_string($v)) {
                        $this->assertFalse(str_starts_with($v, '='), "Formula tersisa di {$sheet->getTitle()}!{$coord}: {$v}");
                    }
                }
            }

            $wb->disconnectWorksheets();
        } finally {
            if (isset($path) && file_exists($path)) {
                @unlink($path);
            }
        }
    }

    public function test_build_falls_back_to_dash_and_expands_rows_beyond_capacity(): void
    {
        $items = [];
        for ($i = 1; $i <= 30; $i++) {
            $items[] = ['code' => "K{$i}", 'name' => "Barang {$i}", 'qty' => $i];
        }

        $path = CekImportService::build('PO1', '', '', '', $items);

        try {
            $wb = IOFactory::load($path);
            $import = $wb->getSheet(0);
            $this->assertSame('RI : ', $import->getCell('E5')->getValue());
            $this->assertSame(': -', $import->getCell('C9')->getValue());
            $this->assertSame(': -', $import->getCell('C10')->getValue());
            // Baris ke-30 jatuh di baris 44 (15 + 29), footer ikut terdorong.
            $this->assertSame(30, $import->getCell('A44')->getValue());
            $this->assertSame('K30', $import->getCell('B44')->getValue());
            // Footer (CHECKER / KA WAREHOUSE) terdorong 6 baris ke bawah, tidak tertimpa item.
            $this->assertSame('CHECKER', trim((string) $import->getCell('B51')->getValue()));
            $this->assertSame('KA WAREHOUSE', trim((string) $import->getCell('F51')->getValue()));
            // Nama file mengikuti format "PO - (Vendor)".
            $this->assertSame('PO1 - (-).xlsx', basename($path));
            $wb->disconnectWorksheets();
        } finally {
            if (isset($path) && file_exists($path)) {
                @unlink($path);
            }
        }
    }

    public function test_filename_format(): void
    {
        $this->assertSame('PO01616 - (PT Tripatria).xlsx', CekImportService::filename('PO01616', 'PT Tripatria'));
        $this->assertSame('PO01616 - (OTH PT Tripatria).xlsx', CekImportService::filename('PO01616', 'OTH PT Tripatria'));
        // Karakter ilegal Windows disanitasi, spasi berlebih dirapikan.
        $this->assertSame('PO_1 - (PT A_B).xlsx', CekImportService::filename('PO/1', 'PT A/B'));
        $this->assertSame('- - (-).xlsx', CekImportService::filename('', ''));
    }

    public function test_split_product_and_compose_address(): void
    {
        $this->assertSame(['ABC', 'Nama Barang'], CekImportService::splitProduct([1, '[ABC] Nama Barang']));
        $this->assertSame('-', CekImportService::composeAddress(null));
        $this->assertSame('-', CekImportService::composeAddress(['street' => false, 'street2' => '', 'city' => null]));
        $this->assertSame(
            'Jl. A, Blok B, Jakarta, 12345',
            CekImportService::composeAddress(['street' => 'Jl. A', 'street2' => 'Blok B', 'city' => 'Jakarta', 'zip' => '12345'])
        );
    }

    public function test_sn_groups_expand_by_qty(): void
    {
        $groups = CekImportService::snGroups([
            ['name' => '[A001] Barang', 'lines' => [
                ['lot' => 'A', 'qty' => 3],
                ['lot' => 'B', 'qty' => 1],
            ]],
            ['name' => '[B002] Barang', 'lines' => [
                ['lot' => 'SN001', 'qty' => 2],
            ]],
        ]);

        // SN A qty 3 → 3 baris A, dst (lot punya kolom Qty, SN diwujudkan ke bawah).
        $this->assertSame(['A', 'A', 'A', 'B'], $groups[0]['serials']);
        $this->assertSame(['SN001', 'SN001'], $groups[1]['serials']);
    }

    public function test_product_blocks_group_per_product(): void
    {
        $blocks = CekImportService::productBlocks([
            ['product_id' => [11, '[A001] Barang Lot'], 'qty_done' => 25, 'lot_id' => [5, 'LOT9.'], 'expired_date' => '2027-01-15', 'lot_name' => false],
            ['product_id' => [11, '[A001] Barang Lot'], 'qty_done' => 10, 'lot_id' => [6, 'LOT10'], 'expired_date' => '2027-02-01', 'lot_name' => false],
            ['product_id' => [22, '[B002] Barang SN'], 'qty_done' => 1, 'lot_id' => [7, 'SN001'], 'expired_date' => false, 'lot_name' => false],
            ['product_id' => [22, '[B002] Barang SN'], 'qty_done' => 1, 'lot_id' => [8, 'SN002'], 'expired_date' => false, 'lot_name' => false],
            ['product_id' => [33, '[C003] Nol'], 'qty_done' => 0, 'lot_id' => false, 'expired_date' => false, 'lot_name' => false],
        ]);

        // Satu blok per produk; produk dengan qty 0 tidak ikut.
        $this->assertCount(2, $blocks);
        $this->assertSame('[A001] Barang Lot', $blocks[0]['name']);
        $this->assertSame([
            ['lot' => 'LOT9/2027.01.15', 'qty' => 25],
            ['lot' => 'LOT10/2027.02.01', 'qty' => 10],
        ], $blocks[0]['lines']);
        $this->assertSame('[B002] Barang SN', $blocks[1]['name']);
        $this->assertSame([
            ['lot' => 'SN001', 'qty' => 1],
            ['lot' => 'SN002', 'qty' => 1],
        ], $blocks[1]['lines']);
    }

    public function test_build_filled_writes_demand_done_note_lot_sn(): void
    {
        $path = CekImportService::buildFilled(
            'PO01617',
            'CENT/IN/02573',
            'Vendor X',
            'Jl. Contoh',
            'cek PROSES_OK',
            [
                ['code' => 'A001', 'name' => '[A001] Barang Lot', 'demand' => 35, 'done' => 35],
                ['code' => 'B002', 'name' => '[B002] Barang SN', 'demand' => 2, 'done' => 2],
            ],
            [
                ['name' => '[A001] Barang Lot', 'lines' => [
                    ['lot' => 'LOT9/2027.01.15', 'qty' => 25],
                    ['lot' => 'LOT10/2027.02.01', 'qty' => 10],
                ]],
                ['name' => '[A003] Barang Lot 2', 'lines' => [
                    ['lot' => 'LOTX', 'qty' => 5],
                ]],
            ],
            [
                ['name' => '[B002] Barang SN', 'serials' => ['SN001', 'SN002']],
                ['name' => '[A001] Barang Lot', 'serials' => ['LOT9/2027.01.15', 'LOT10/2027.02.01']],
            ]
        );

        try {
            $this->assertSame('PO01617 - (Vendor X) - CENT_IN_02573 - TERISI.xlsx', basename($path));
            $wb = IOFactory::load($path);
            $import = $wb->getSheet(0);
            // D = demand, E = datang.
            $this->assertEquals(35, $import->getCell('D15')->getValue());
            $this->assertEquals(35, $import->getCell('E15')->getValue());
            $this->assertEquals(2, $import->getCell('D16')->getValue());
            $this->assertEquals(2, $import->getCell('E16')->getValue());
            $this->assertNull($import->getCell('F15')->getValue());
            // Catatan hanya di sheet cek import.
            $this->assertSame('cek PROSES_OK', $import->getCell('A40')->getValue());

            $lot = null;
            $sn = null;
            foreach ($wb->getAllSheets() as $sheet) {
                if (trim($sheet->getTitle()) === 'lot') {
                    $lot = $sheet;
                }
                if (trim($sheet->getTitle()) === 'sn') {
                    $sn = $sheet;
                }
            }
            $this->assertNotNull($lot);
            $this->assertNotNull($sn);

            // Blok lot pertama memakai template.
            $this->assertSame(' Nama Item : [A001] Barang Lot', $lot->getCell('A5')->getValue());
            $this->assertSame('LOT9/2027.01.15', $lot->getCell('C9')->getValue());
            $this->assertEquals(25, $lot->getCell('D9')->getValue());
            $this->assertSame('LOT10/2027.02.01', $lot->getCell('C10')->getValue());
            // Sub Total = running total Qty ke bawah (25, 25+10).
            $this->assertEquals(25, $lot->getCell('E9')->getValue());
            $this->assertEquals(35, $lot->getCell('E10')->getValue());
            // Template dipangkas: 2 lot → 5 baris, footer tepat di bawahnya.
            $this->assertNull($lot->getCell('C13')->getValue());
            $this->assertNull($lot->getCell('E13')->getValue());
            $this->assertSame('FORM/WH/005/20.2', $lot->getCell('F14')->getValue());
            // Border tabel tiap blok: row pertama top thin, row terakhir bottom thin.
            $this->assertSame('thin', $lot->getStyle('A9')->getBorders()->getTop()->getBorderStyle());
            $this->assertSame('hair', $lot->getStyle('A10')->getBorders()->getTop()->getBorderStyle());
            $this->assertSame('thin', $lot->getStyle('A13')->getBorders()->getBottom()->getBorderStyle());
            $this->assertSame('thin', $lot->getStyle('E13')->getBorders()->getBottom()->getBorderStyle());

            // Blok lot kedua di bawah footer pertama.
            $block2 = null;
            for ($r = 1; $r <= $lot->getHighestRow(); $r++) {
                if (trim((string) $lot->getCell("A{$r}")->getValue()) === 'Nama Item : [A003] Barang Lot 2') {
                    $block2 = $r;
                    break;
                }
            }
            $this->assertNotNull($block2);
            $this->assertSame('LOTX', $lot->getCell('C'.($block2 + 4))->getValue());
            $this->assertEquals(5, $lot->getCell('D'.($block2 + 4))->getValue());
            // Sub Total blok kedua mulai dari 0 lagi (reset per item).
            $this->assertEquals(5, $lot->getCell('E'.($block2 + 4))->getValue());
            // Blok lot minimal 5 baris; nomor hanya 1..qty, sisanya kosong.
            $this->assertSame(1, $lot->getCell('A'.($block2 + 4))->getValue());
            $this->assertNull($lot->getCell('A'.($block2 + 8))->getValue());
            $this->assertNull($lot->getCell('C'.($block2 + 8))->getValue());
            $this->assertNull($lot->getCell('E'.($block2 + 8))->getValue());
            // Logo blok lanjutan 3 baris di atas judul (pola lot3).
            $lotLogos = [];
            foreach ($lot->getDrawingCollection() as $drawing) {
                $lotLogos[] = $drawing->getCoordinates();
            }
            $this->assertCount(2, $lotLogos);
            $this->assertContains('A'.($block2 - 4), $lotLogos);
            // Tgl blok lanjutan disalin sebagai value (bukan =F6).
            $this->assertSame($lot->getCell('F6')->getValue(), $lot->getCell('F'.($block2 + 1))->getValue());

            // Final: tepat 4 sheet (cek import, cek by karton, lot, sn).
            $titles = array_map(fn ($s) => trim((string) $s->getTitle()), $wb->getAllSheets());
            $this->assertCount(4, $titles);
            $this->assertContains('lot', $titles);
            $this->assertContains('sn', $titles);

            // Sheet karton terisi item + qty datang.
            $karton = null;
            foreach ($wb->getAllSheets() as $sheet) {
                if (trim((string) $sheet->getTitle()) === 'cek by karton') {
                    $karton = $sheet;
                    break;
                }
            }
            $this->assertNotNull($karton);
            // Sheet karton terisi value langsung (bukan formula).
            $this->assertSame('A001', $karton->getCell('B13')->getValue());
            $this->assertSame('A001', $karton->getCell('B13')->getCalculatedValue());
            $this->assertSame('[A001] Barang Lot', $karton->getCell('C13')->getValue());
            $this->assertSame('[A001] Barang Lot', $karton->getCell('C13')->getCalculatedValue());
            // QTY karton = qty datang sebagai value.
            $this->assertEquals(35, $karton->getCell('D13')->getValue());
            // Keterangan dikosongkan untuk diisi manual.
            $this->assertNull($karton->getCell('E13')->getValue());

            // Blok SN pertama memakai template.
            $this->assertSame('Nama Item : [B002] Barang SN', $sn->getCell('A5')->getValue());
            $this->assertSame('SN001', $sn->getCell('C9')->getValue());
            $this->assertSame('SN002', $sn->getCell('C10')->getValue());
            // Template dipangkas: 2 SN → 5 baris, footer tepat di bawahnya.
            $this->assertNull($sn->getCell('C13')->getValue());
            $this->assertSame('FORM/WH/005/20.1', $sn->getCell('G14')->getValue());

            // Tiap produk juga ada blok di sheet satunya (lot + /ED di SN).
            $snBlock2 = null;
            for ($r = 1; $r <= $sn->getHighestRow(); $r++) {
                if (trim((string) $sn->getCell("A{$r}")->getValue()) === 'Nama Item : [A001] Barang Lot') {
                    $snBlock2 = $r;
                    break;
                }
            }
            $this->assertNotNull($snBlock2);
            // Blok lanjutan SN: kiri C dulu (LOT9, LOT10), minimal 5 baris.
            $this->assertSame('LOT9/2027.01.15', $sn->getCell('C'.($snBlock2 + 4))->getValue());
            $this->assertSame('LOT10/2027.02.01', $sn->getCell('C'.($snBlock2 + 5))->getValue());
            $this->assertSame(2, $sn->getCell('A'.($snBlock2 + 5))->getValue());
            $this->assertNull($sn->getCell('A'.($snBlock2 + 8))->getValue());
            // Tgl blok lanjutan disalin sebagai value (bukan =G6).
            $this->assertSame($sn->getCell('G6')->getValue(), $sn->getCell('G'.($snBlock2 + 1))->getValue());
            // Logo blok lanjutan 3 baris di atas judul (pola sn3).
            $snLogos = [];
            foreach ($sn->getDrawingCollection() as $drawing) {
                $snLogos[] = $drawing->getCoordinates();
            }
            $this->assertCount(2, $snLogos);
            $this->assertContains('A'.($snBlock2 - 4), $snLogos);

            // Header lot/sn blok pertama = value PO/RI (bukan formula).
            $this->assertSame('RI : CENT/IN/02573', $lot->getCell('A6')->getValue());
            $this->assertSame('PO : PO01617', $lot->getCell('D6')->getValue());
            $this->assertSame('RI : CENT/IN/02573', $sn->getCell('A6')->getValue());
            $this->assertSame('PO : PO01617', $sn->getCell('D6')->getValue());
            // Tidak ada formula tersisa di semua sheet (aman dicopas ke workbook lain).
            foreach ($wb->getAllSheets() as $sheet) {
                foreach ($sheet->getCoordinates(false) as $coord) {
                    $v = $sheet->getCell($coord)->getValue();
                    if (is_string($v)) {
                        $this->assertFalse(str_starts_with($v, '='), "Formula tersisa di {$sheet->getTitle()}!{$coord}: {$v}");
                    }
                }
            }

            $wb->disconnectWorksheets();
        } finally {
            if (isset($path) && file_exists($path)) {
                @unlink($path);
            }
        }
    }

    public function test_sn_blocks_chunked_at_68_per_sheet(): void
    {
        $serials = [];
        for ($i = 1; $i <= 100; $i++) {
            $serials[] = 'SN'.str_pad((string) $i, 3, '0', STR_PAD_LEFT);
        }

        $path = CekImportService::buildFilled(
            'PO1',
            'CENT/IN/1',
            'Vendor',
            'Alamat',
            '',
            [['code' => 'B002', 'name' => '[B002] Barang SN', 'demand' => 100, 'done' => 100]],
            [],
            [['name' => '[B002] Barang SN', 'serials' => $serials]],
        );

        try {
            $wb = IOFactory::load($path);
            $sn = null;
            foreach ($wb->getAllSheets() as $sheet) {
                if (trim($sheet->getTitle()) === 'sn') {
                    $sn = $sheet;
                    break;
                }
            }
            $this->assertNotNull($sn);

            // Blok 1: penuh 68 (kiri 1-34, kanan 35-68).
            $this->assertSame('SN001', $sn->getCell('C9')->getValue());
            $this->assertSame('SN034', $sn->getCell('C42')->getValue());
            $this->assertSame('SN035', $sn->getCell('G9')->getValue());
            $this->assertSame('SN068', $sn->getCell('G42')->getValue());

            // Blok 2: sisa 32 (kiri 1-16, kanan 17-32), nomor mulai dari 1 lagi.
            $block2 = null;
            $seenFirst = false;
            for ($r = 1; $r <= $sn->getHighestRow(); $r++) {
                if (trim((string) $sn->getCell("A{$r}")->getValue()) === 'Nama Item : [B002] Barang SN') {
                    if (! $seenFirst) {
                        $seenFirst = true;

                        continue;
                    }
                    $block2 = $r;

                    break;
                }
            }
            $this->assertNotNull($block2);
            $this->assertSame(1, $sn->getCell('A'.($block2 + 4))->getValue());
            $this->assertSame('SN069', $sn->getCell('C'.($block2 + 4))->getValue());
            $this->assertSame('SN100', $sn->getCell('G'.($block2 + 19))->getValue());
            $this->assertSame(16, $sn->getCell('A'.($block2 + 19))->getValue());
            $this->assertSame(32, $sn->getCell('E'.($block2 + 19))->getValue());

            $wb->disconnectWorksheets();
        } finally {
            if (isset($path) && file_exists($path)) {
                @unlink($path);
            }
        }
    }
}
