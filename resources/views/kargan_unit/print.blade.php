<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kartu Garansi - {{ $productLabel }} ({{ $items->count() }} SN)</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, Helvetica, sans-serif;
            background: #e5e7eb;
            color: #111;
        }

        .toolbar {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            z-index: 10;
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 10px 16px;
            background: #fff;
            border-bottom: 1px solid #d1d5db;
            font-size: 13px;
        }

        .toolbar .btn {
            padding: 6px 14px;
            border: 1px solid #111;
            background: #111;
            color: #fff;
            border-radius: 6px;
            cursor: pointer;
            font-size: 13px;
        }

        .card {
            width: 148mm;
            height: 105mm;
            background: #fff;
            padding: 7mm 10mm 6mm;
            display: flex;
            flex-direction: column;
            page-break-after: always;
            break-after: page;
            overflow: hidden;
        }

        .card:last-child {
            page-break-after: auto;
            break-after: auto;
        }

        .rows {
            width: 100%;
            border-collapse: collapse;
            font-size: 11pt;
        }

        .rows td {
            padding: 1.6mm 0;
            vertical-align: top;
        }

        .rows td.label {
            width: 38mm;
            font-weight: bold;
        }

        .rows td.sep {
            width: 5mm;
            text-align: center;
        }

        .rows td.sn {
            font-size: 11pt;
            font-weight: bold;
        }

        .stamp-row {
            margin-top: auto;
            text-align: right;
            /* Ruang kosong di bawah untuk stempel tanggal manual. */
            padding-bottom: 8mm;
            padding-right: 6mm;
        }

        .stamp-row img {
            height: 22mm;
        }

        @media screen {
            .sheet {
                display: flex;
                flex-direction: column;
                align-items: center;
                gap: 14px;
                padding: 64px 12px 24px;
            }

            .card {
                box-shadow: 0 2px 10px rgba(0, 0, 0, .25);
            }
        }

        @media print {
            body {
                background: #fff;
            }

            .toolbar {
                display: none;
            }

            .sheet {
                padding: 0;
            }

            .card {
                box-shadow: none;
                margin: 0;
            }

            @page {
                size: 148mm 105mm;
                margin: 0;
            }
        }
    </style>
</head>

<body>
    <div class="toolbar">
        <button class="btn" onclick="window.print()">Cetak</button>
        <span>{{ $productLabel }} · {{ $items->count() }} kartu (A6 landscape, 1 SN = 1 halaman)</span>
    </div>

    <div class="sheet">
        @foreach ($items as $sn)
            <div class="card">
                <table class="rows">
                    <tr>
                        <td class="label">Nama Pabrikan</td>
                        <td class="sep">:</td>
                        <td>{{ $vendor }}</td>
                    </tr>
                    <tr>
                        <td class="label">Nama Produk</td>
                        <td class="sep">:</td>
                        <td>{{ $productLabel }}</td>
                    </tr>
                    <tr>
                        <td class="label">Nomor Seri</td>
                        <td class="sep">:</td>
                        <td class="sn">{{ $sn }}</td>
                    </tr>
                    <tr>
                        <td class="label">Garansi</td>
                        <td class="sep">:</td>
                        <td>{{ $masa }}</td>
                    </tr>
                </table>
                <div class="stamp-row">
                    <img src="{{ asset('images/kargan_logo.png') }}" alt="Stempel Mitra Asa Pratama">
                </div>
            </div>
        @endforeach
    </div>

    <script>
        window.onload = function() {
            window.print();
            window.addEventListener('afterprint', function() {
                window.close();
            });
            let isPrinting = true;
            window.onfocus = function() {
                if (isPrinting) {
                    isPrinting = false;
                    setTimeout(function() {
                        window.close();
                    }, 100);
                }
            };
        }
    </script>
</body>

</html>
