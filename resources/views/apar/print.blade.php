<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Form Pemeriksaan APAR{{ count($forms) === 1 ? ' - '.$forms[0]['apar']->area : '' }}</title>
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

        .logo {
            display: block;
            width: 94px;
            height: auto;
            margin-bottom: 6pt;
        }

        .title {
            font-size: 12pt;
            font-weight: normal;
            text-align: center;
            line-height: 14.1pt;
            margin: 0;
        }

        .info {
            display: grid;
            grid-template-columns: 25% 1fr;
            font-size: 10pt;
            line-height: 14.1pt;
            margin-top: 2pt;
        }

        table.check {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            font-size: 10pt;
            margin-top: 14pt;
        }

        table.check th,
        table.check td {
            border: 1px solid #000;
            padding: 1pt 3pt;
            height: 14.1pt;
            box-sizing: border-box;
            text-align: center;
            vertical-align: middle;
            font-weight: normal;
        }

        .steps {
            display: grid;
            grid-template-columns: 32fr 38.4fr 34.6fr;
            column-gap: 8pt;
            margin-top: 4pt;
        }

        .steps .img {
            text-align: center;
        }

        .steps .img img {
            max-width: 100%;
            height: auto;
        }

        .steps .txt {
            font-size: 10pt;
            line-height: 14.1pt;
        }

        .steps .txt p {
            margin: 0 0 12pt 0;
        }

        .footer-code {
            text-align: right;
            font-size: 10pt;
            font-weight: bold;
            margin-top: 38pt;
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

            .form-sheet {
                page-break-after: always;
            }

            .form-sheet:last-child {
                page-break-after: auto;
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

    @foreach ($forms as $form)
        @php
            $apar = $form['apar'];
            $expired = $form['expired'];
            $checkDates = $form['checkDates'];
            $totalRows = $form['totalRows'];
        @endphp
    <div class="page form-sheet">
        <img class="logo" src="{{ asset('master/apar/images/logo.png') }}" alt="Mitra Asa Pratama">

        <h1 class="title">FORM PEMERIKSAAN ALAT PEMADAM API RINGAN (APAR)</h1>

        <div class="info">
            <div>Lokasi APAR</div>
            <div>: {{ $apar->lokasi }}</div>
        </div>
        <div class="info">
            <div>Tanggal Kadaluarsa APAR</div>
            <div>: {{ $apar->jadwal?->format('d/m/Y') }} - {{ $expired?->format('d/m/Y') }}</div>
        </div>

        <table class="check">
            <colgroup>
                <col style="width: 3.54%">
                <col style="width: 10.88%">
                <col style="width: 7.35%">
                <col style="width: 8.71%">
                <col style="width: 8.71%">
                <col style="width: 8.71%">
                <col style="width: 8.71%">
                <col style="width: 10.48%">
                <col style="width: 12.79%">
                <col style="width: 5.17%">
                <col style="width: 14.97%">
            </colgroup>
            <thead>
                <tr>
                    <th rowspan="2">No</th>
                    <th rowspan="2">Tanggal</th>
                    <th colspan="5">Kondisi Luar Tabung</th>
                    <th rowspan="2">Perawatan</th>
                    <th rowspan="2">Diperiksa Oleh</th>
                    <th rowspan="2">Paraf</th>
                    <th rowspan="2">Catatan</th>
                </tr>
                <tr>
                    <th>Tabung</th>
                    <th>Pin Segel</th>
                    <th>Selang</th>
                    <th>Nozzole</th>
                    <th>Dikocok</th>
                </tr>
            </thead>
            <tbody>
                @for ($row = 0; $row < $totalRows; $row++)
                    <tr>
                        <td>{{ isset($checkDates[$row]) ? $row + 1 : '' }}</td>
                        <td>{{ isset($checkDates[$row]) ? $checkDates[$row]->format('d/m/Y') : '' }}</td>
                        <td></td>
                        <td></td>
                        <td></td>
                        <td></td>
                        <td></td>
                        <td></td>
                        <td></td>
                        <td></td>
                        <td></td>
                    </tr>
                @endfor
            </tbody>
        </table>

        <div class="steps">
            <div class="img"><img src="{{ asset('master/apar/images/manometer.png') }}" alt="Jarum manometer APAR" style="width: 218px"></div>
            <div class="img"><img src="{{ asset('master/apar/images/langkah-flip.png') }}" alt="Cara memegang dan membalik APAR" style="width: 200px"></div>
            <div class="img"><img src="{{ asset('master/apar/images/langkah-putar.png') }}" alt="Cara memutar tabung APAR" style="width: 196px"></div>
        </div>

        <div class="steps txt">
            <div>
                <p>Pastikan jarum Manometer di zona hijau</p>
            </div>
            <div>
                <p>Ambil APAR, 1 tangan memegang bagian atas tabung, tangan satunya lagi memegang bawah tabung.</p>
                <p>Bagian atas tabung di balik ke bawah</p>
                <p>Diamkan selama 10 detik hingga powder turun</p>
            </div>
            <div>
                <p>Putar tabung ke posisi semula</p>
                <p>Ulangi Proses hingga 5 kali</p>
                <p>Setelah melakukan pemeriksaan catat pemeriksaan di tabel.</p>
            </div>
        </div>

        <div class="footer-code">FORM/GA/019/23</div>
    </div>
    @endforeach
</body>

</html>
