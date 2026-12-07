<?php

use Illuminate\Support\Carbon;
use Intervention\Image\Laravel\Facades\Image;

function terbilang($x)
{
    $angka = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];

    if ($x < 12) {
        return ' '.$angka[$x];
    } elseif ($x < 20) {
        return terbilang($x - 10).' belas';
    } elseif ($x < 100) {
        return terbilang($x / 10).' puluh'.terbilang($x % 10);
    } elseif ($x < 200) {
        return 'seratus'.terbilang($x - 100);
    } elseif ($x < 1000) {
        return terbilang($x / 100).' ratus'.terbilang($x % 100);
    } elseif ($x < 2000) {
        return 'seribu'.terbilang($x - 1000);
    } elseif ($x < 1000000) {
        return terbilang($x / 1000).' ribu'.terbilang($x % 1000);
    } elseif ($x < 1000000000) {
        return terbilang($x / 1000000).' juta'.terbilang($x % 1000000);
    }
}

function xmlEntities($str)
{
    $xml = ['&#34;', '&#38;', '&#38;', '&#60;', '&#62;', '&#160;', '&#161;', '&#162;', '&#163;', '&#164;', '&#165;', '&#166;', '&#167;', '&#168;', '&#169;', '&#170;', '&#171;', '&#172;', '&#173;', '&#174;', '&#175;', '&#176;', '&#177;', '&#178;', '&#179;', '&#180;', '&#181;', '&#182;', '&#183;', '&#184;', '&#185;', '&#186;', '&#187;', '&#188;', '&#189;', '&#190;', '&#191;', '&#192;', '&#193;', '&#194;', '&#195;', '&#196;', '&#197;', '&#198;', '&#199;', '&#200;', '&#201;', '&#202;', '&#203;', '&#204;', '&#205;', '&#206;', '&#207;', '&#208;', '&#209;', '&#210;', '&#211;', '&#212;', '&#213;', '&#214;', '&#215;', '&#216;', '&#217;', '&#218;', '&#219;', '&#220;', '&#221;', '&#222;', '&#223;', '&#224;', '&#225;', '&#226;', '&#227;', '&#228;', '&#229;', '&#230;', '&#231;', '&#232;', '&#233;', '&#234;', '&#235;', '&#236;', '&#237;', '&#238;', '&#239;', '&#240;', '&#241;', '&#242;', '&#243;', '&#244;', '&#245;', '&#246;', '&#247;', '&#248;', '&#249;', '&#250;', '&#251;', '&#252;', '&#253;', '&#254;', '&#255;'];
    $html = ['&quot;', '&amp;', '&amp;', '&lt;', '&gt;', '&nbsp;', '&iexcl;', '&cent;', '&pound;', '&curren;', '&yen;', '&brvbar;', '&sect;', '&uml;', '&copy;', '&ordf;', '&laquo;', '&not;', '&shy;', '&reg;', '&macr;', '&deg;', '&plusmn;', '&sup2;', '&sup3;', '&acute;', '&micro;', '&para;', '&middot;', '&cedil;', '&sup1;', '&ordm;', '&raquo;', '&frac14;', '&frac12;', '&frac34;', '&iquest;', '&Agrave;', '&Aacute;', '&Acirc;', '&Atilde;', '&Auml;', '&Aring;', '&AElig;', '&Ccedil;', '&Egrave;', '&Eacute;', '&Ecirc;', '&Euml;', '&Igrave;', '&Iacute;', '&Icirc;', '&Iuml;', '&ETH;', '&Ntilde;', '&Ograve;', '&Oacute;', '&Ocirc;', '&Otilde;', '&Ouml;', '&times;', '&Oslash;', '&Ugrave;', '&Uacute;', '&Ucirc;', '&Uuml;', '&Yacute;', '&THORN;', '&szlig;', '&agrave;', '&aacute;', '&acirc;', '&atilde;', '&auml;', '&aring;', '&aelig;', '&ccedil;', '&egrave;', '&eacute;', '&ecirc;', '&euml;', '&igrave;', '&iacute;', '&icirc;', '&iuml;', '&eth;', '&ntilde;', '&ograve;', '&oacute;', '&ocirc;', '&otilde;', '&ouml;', '&divide;', '&oslash;', '&ugrave;', '&uacute;', '&ucirc;', '&uuml;', '&yacute;', '&thorn;', '&yuml;'];
    $str = str_replace($html, $xml, $str);
    $str = str_ireplace($html, $xml, $str);

    return $str;
}

function jam($date, $hours = 7)
{
    if (empty($date)) {
        return '';
    }

    return Carbon::parse($date, 'UTC')->setTimezone(config('app.timezone'))->toDateTimeString();
}

function pecah_code($string)
{
    if (! is_array($string) || count($string) === 0) {
        return [0, '-', '-'];
    }

    $id = $string[0] ?? 0;
    $code = '-';
    $name = '-';

    if (isset($string[1])) {
        $productString = $string[1];
        preg_match('/\[(.*?)\] (.*)/', $productString, $matches);

        $code = $matches[1] ?? '-';
        $name = $matches[2] ?? '-';
    }

    return [$id, $code, $name];
}

function get_name($string)
{
    if (is_array($string) && isset($string[1])) {
        return $string[1];
    }

    return null;
}

function scaleDown($file, int $size = 800)
{
    $image = Image::read($file);
    $image->orient();
    $image->scaleDown($size);

    return $image;
}

function getFolderSize($path)
{
    $totalSize = 0;
    if (! is_dir($path)) {
        return 0;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path)) as $file) {
        if ($file->isFile()) {
            $totalSize += $file->getSize();
        }
    }

    return $totalSize;
}

function formatBytes($bytes)
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    while ($bytes >= 1024 && $i < count($units) - 1) {
        $bytes /= 1024;
        $i++;
    }

    return round($bytes, 2).' '.$units[$i];
}

function parseNumberList($str)
{
    $result = [];
    // Normalisasi "2 - 4" → "2-4" dulu agar spasi di sekitar strip
    // tidak dianggap pemisah. Lalu pecah per koma / spasi / titik-koma.
    // Dukung campuran "1-3, 5" / "1-3 5".
    $normalized = preg_replace('/\s*-\s*/', '-', (string) $str);
    $parts = preg_split('/[,\s;]+/', $normalized) ?: [];

    foreach ($parts as $p) {
        $p = trim((string) $p);
        if ($p === '') {
            continue;
        }
        if (strpos($p, '-') !== false) {
            // Jika range, contoh: "3-5" (spasi di sekitar strip ditoleransi)
            if (! preg_match('/^(\d+)\s*-\s*(\d+)$/', $p, $m)) {
                continue;
            }
            $start = (int) $m[1];
            $end = (int) $m[2];
            if ($start <= 0 || $end < $start) {
                continue;
            }
            // Guard agar range liar tidak meledak.
            if ($end - $start > 5000) {
                continue;
            }
            for ($i = $start; $i <= $end; $i++) {
                $result[] = $i;
            }
        } elseif (ctype_digit($p)) {
            // Jika angka tunggal
            if ((int) $p > 0) {
                $result[] = (int) $p;
            }
        }
    }

    return $result;
}

function parseDecimal($value, $decimals = 2)
{
    if (empty($value)) {
        return number_format(0, $decimals, '.', '');
    }

    // ubah ke string & ganti koma jadi titik
    $num = str_replace(',', '.', (string) $value);

    // parse ke float
    $num = floatval($num);

    // handle NaN (floatval udah aman, tapi jaga-jaga)
    if (! is_numeric($num)) {
        $num = 0;
    }

    // format decimal
    return number_format($num, $decimals, '.', '');
}

/**
 * Bersihkan penanda unik Odoo di ujung nama lot.
 * Odoo menolak lot sama dalam satu receipt, sehingga lot duplikat ditandai
 * dengan titik/koma di ujung ("22E2.", "22E2,") agar unique. Lot aslinya
 * tanpa tanda itu, jadi kupas sebelum disimpan/ditampilkan.
 */
function clean_lot_name(mixed $lot): string
{
    return rtrim(trim((string) ($lot ?? '')), '.,');
}

function odoo_datetime($datetime, string $format = 'd/m/Y H:i'): string
{
    if (empty($datetime) || $datetime === false || $datetime === 'False') {
        return 'False';
    }

    $value = trim((string) $datetime);

    // Field date-only Odoo (Y-m-d) tidak mengandung jam: paksa jam 00:00
    // (`!`) agar tidak memakai jam server saat ini lalu kena shift +7.
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return Carbon::createFromFormat('!Y-m-d', $value, 'UTC')
            ->setTimezone(config('app.timezone'))
            ->format($format);
    }

    // Terima pemisah T (datetime-local) dan detik opsional.
    $normalized = str_replace('T', ' ', $value);
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $normalized)) {
        $normalized .= ':00';
    }

    try {
        return Carbon::createFromFormat('Y-m-d H:i:s', $normalized, 'UTC')
            ->setTimezone(config('app.timezone'))
            ->format($format);
    } catch (Throwable) {
        return Carbon::parse($value, 'UTC')
            ->setTimezone(config('app.timezone'))
            ->format($format);
    }
}
