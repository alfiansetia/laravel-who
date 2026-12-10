<?php

namespace Tests\Feature;

use App\Models\KarganUnit;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class KarganUnitBenchTest extends TestCase
{
    use RefreshDatabase;

    public function test_bench_download_500(): void
    {
        $product = Product::create(['code' => 'PBENCH', 'name' => 'Bench Product']);
        $unit = KarganUnit::create(['product_id' => $product->id, 'masa' => 2]);
        $rows = [];
        for ($i = 1; $i <= 500; $i++) {
            $rows[] = ['kargan_unit_id' => $unit->id, 'sn' => sprintf('SN-BENCH-%04d', $i)];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            $unit->items()->insert($chunk);
        }

        $start = microtime(true);
        $res = $this->get('/kargan-units/'.$unit->id.'/download');
        $elapsed = microtime(true) - $start;

        $res->assertOk();
        fwrite(STDERR, sprintf("\n[BENCH] 500 SN download: %.2fs\n", $elapsed));

        $file = $res->getFile()->getPathname();
        $zip = new ZipArchive;
        $zip->open($file);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        $this->assertStringContainsString('SN-BENCH-0001', $xml);
        $this->assertStringContainsString('SN-BENCH-0500', $xml);
        $this->assertStringNotContainsString('${', $xml);
        // 1 halaman per SN = 499 page break + 1 halaman terakhir tanpa break.
        $this->assertSame(499, substr_count($xml, '<w:br w:type="page"/>'));
        $this->assertLessThan(15, $elapsed, 'Download 500 SN harus < 15 detik.');
    }
}
