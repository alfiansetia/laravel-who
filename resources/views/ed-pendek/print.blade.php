<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan Weekly Strip &amp; Produk ED Dekat - {{ $reportDate->translatedFormat('d M Y') }}</title>
    <style>
        body {
            font-family: 'Calibri', 'Arial', sans-serif;
            margin: 0;
            padding: 20px;
            background-color: #f0f0f0;
            color: #000;
        }

        .page {
            width: 210mm;
            min-height: 297mm;
            padding: 8mm 10mm 6mm;
            margin: 10px auto;
            background: white;
            box-shadow: 0 0 10px rgba(0, 0, 0, 0.1);
            position: relative;
            box-sizing: border-box;
        }

        .controls {
            width: 210mm;
            margin: 0 auto 10px auto;
            display: flex;
            justify-content: flex-end;
            gap: 10px;
        }

        .btn {
            padding: 8px 16px;
            border-radius: 4px;
            cursor: pointer;
            font-weight: bold;
            text-decoration: none;
            border: none;
        }

        .btn-print {
            background-color: #007bff;
            color: white;
        }

        .btn-close {
            background-color: #6c757d;
            color: white;
        }

        .header-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 6pt;
        }

        .logo {
            display: block;
            width: 34mm;
            height: auto;
        }

        .legend {
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 2pt;
            font-size: 9pt;
        }

        .legend .item {
            display: flex;
            align-items: center;
            gap: 4pt;
        }

        .legend .swatch {
            display: inline-block;
            width: 10pt;
            height: 10pt;
            border: 1px solid #999;
        }

        .swatch-near {
            background-color: #ffff00;
        }

        .swatch-expired {
            background-color: #ff0000;
        }

        .title {
            color: #ff0000;
            font-size: 12pt;
            font-weight: bold;
            text-align: left;
            line-height: 14.1pt;
            margin: 0;
        }

        .report-date {
            font-size: 10pt;
            text-align: right;
            margin-top: 2pt;
        }

        table.report {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            font-size: 10pt;
            margin-top: 10pt;
        }

        table.report th,
        table.report td {
            border: 1px solid #000;
            padding: 1pt 3pt;
            height: 14.1pt;
            box-sizing: border-box;
            text-align: left;
            vertical-align: top;
            font-weight: normal;
        }

        table.report th {
            text-align: center;
        }

        table.report td.qty {
            text-align: center;
        }

        table.report td.no {
            text-align: center;
        }

        table.report td.qty-expired {
            background-color: #ff0000;
        }

        table.report td.qty-near {
            background-color: #ffff00;
        }

        table.report tr.spacer td {
            height: 14.1pt;
        }

        .remark-expired {
            color: #ff0000;
            font-weight: bold;
        }

        .parent-unit {
            color: #ff0000;
        }

        .footer-code {
            text-align: right;
            font-size: 10pt;
            margin-top: 12pt;
        }

        @media print {
            @page {
                size: A4 portrait;
                margin: 0;
            }

            body {
                background: white;
                padding: 0;
                margin: 0;
            }

            .page {
                margin: 0;
                padding: 8mm 10mm 6mm 10mm;
                box-shadow: none;
                width: 100%;
                min-height: 0;
                zoom: 0.9;
            }

            .controls {
                display: none !important;
            }
        }
    </style>
</head>

<body>
    <div class="controls no-print">
        <button class="btn btn-close" onclick="window.close()">Tutup</button>
        <button class="btn btn-print" onclick="window.print()">Cetak</button>
    </div>

    <div class="page">
        <div class="header-top">
            <img class="logo" src="{{ asset('images/map.png') }}" alt="Logo">
            <div class="legend">
                <div class="item"><span>Note :</span></div>
                <div class="item"><span class="swatch swatch-near"></span><span>Mendekati Expired</span></div>
                <div class="item"><span class="swatch swatch-expired"></span><span>Expired</span></div>
            </div>
        </div>

        <h1 class="title">LAPORAN WEEKLY STRIP &amp; PRODUK ED DEKAT / (-6 Bulan)</h1>
        <h1 class="title">WAREHOUSE BIZPARK</h1>
        <div class="report-date">Tgl : {{ $reportDate->locale('id')->translatedFormat('d M Y') }}</div>

        <table class="report">
            <colgroup>
                <col style="width: 4%">
                <col style="width: 19%">
                <col style="width: 29%">
                <col style="width: 24%">
                <col style="width: 7%">
                <col style="width: 17%">
            </colgroup>
            <thead>
                <tr>
                    <th>No</th>
                    <th>Item</th>
                    <th>Description</th>
                    <th>Lot / Ed</th>
                    <th>Qty</th>
                    <th>Remark</th>
                </tr>
            </thead>
            <tbody>
                @php
                    $no = 0;
                    $prevItemCode = null;
                    $physicalRows = 0;
                @endphp
                @foreach ($rows as $row)
                    @php
                        $isFirstOfItem = $row->item_code !== $prevItemCode;
                        // Tiap item baru dijeda 1 baris kosong (seperti template
                        // ed_pendek.xlsx baris 9-46); lot lanjutan item yang
                        // sama tidak dijeda dan tidak bernomor baru.
                        $showSpacer = $isFirstOfItem && $prevItemCode !== null;
                        $physicalRows += $showSpacer ? 2 : 1;
                        if ($isFirstOfItem) {
                            $no++;
                            $prevItemCode = $row->item_code;
                        }

                        $expired = $row->expiry_date !== null && $row->expiry_date->startOfDay()->lte($reportDate);
                        // Mendekati expired: ED di bulan laporan yang sama dan belum lewat.
                        $nearExpired = ! $expired && $row->expiry_date !== null
                            && $row->expiry_date->year === $reportDate->year
                            && $row->expiry_date->month === $reportDate->month;

                        $description = trim((string) ($row->description ?? ''));

                        $lotEd = $row->lot_number;
                        if ($row->expiry_date !== null) {
                            $lotEd .= ' / Ed. '.$row->expiry_date->format($row->expiry_is_month_only ? 'Y.m' : 'Y.m.d');
                        }

                        $remark = trim((string) ($row->remark ?? ''));
                        if ($remark === '' && $expired) {
                            $remark = 'Expired';
                        }
                    @endphp
                    @if ($showSpacer)
                        <tr class="spacer"><td></td><td></td><td></td><td></td><td></td><td></td></tr>
                    @endif
                    <tr>
                        <td class="no">{{ $isFirstOfItem ? $no : '' }}</td>
                        <td>{{ $isFirstOfItem ? $row->item_code : '' }}</td>
                        <td>{{ $isFirstOfItem ? $description : '' }}@if ($isFirstOfItem && $row->parent_code)<span class="parent-unit">{{ ($description !== '' ? ' ' : '').'(Dalam Unit '.$row->parent_code.')' }}</span>@endif</td>
                        <td>{{ $lotEd }}</td>
                        <td class="qty {{ $expired ? 'qty-expired' : ($nearExpired ? 'qty-near' : '') }}">{{ number_format((int) $row->qty, 0, '.', ',') }}</td>
                        <td class="{{ $expired ? 'remark-expired' : '' }}">{{ $remark }}</td>
                    </tr>
                @endforeach
                {{-- Baris template 9-46 = 38 baris fisik; bila data kurang,
                     sisanya tetap ditampilkan sebagai baris kosong. --}}
                @for ($i = $physicalRows; $i < 38; $i++)
                    <tr class="spacer"><td></td><td></td><td></td><td></td><td></td><td></td></tr>
                @endfor
            </tbody>
        </table>

        <div class="footer-code">FORM/WH/011/20.1</div>
    </div>
</body>

</html>
