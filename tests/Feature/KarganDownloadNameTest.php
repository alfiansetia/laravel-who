<?php

namespace Tests\Feature;

use App\Models\Kargan;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KarganDownloadNameTest extends TestCase
{
    use RefreshDatabase;

    public function test_merged_download_filename_is_short(): void
    {
        $product = Product::create(['code' => 'PK', 'name' => 'Produk K']);
        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            $ids[] = Kargan::create([
                'product_id' => $product->id,
                'date' => '2026-12-01',
                'number' => sprintf('00%d/WAI/XII/2026', $i),
                'sn' => 'SN-'.$i,
                'masa' => '1 Tahun',
                'pic' => 'Karim Ash Shidik',
            ])->id;
        }

        // Bulk: nama file pakai hitungan, bukan join semua nomor.
        $res = $this->get('/kargans/download-docx?ids='.implode(',', $ids));
        $res->assertOk();
        $disp = $res->headers->get('Content-Disposition');
        $this->assertStringContainsString('kargan-gabungan-5dok-', $disp);
        $this->assertLessThan(80, strlen($disp));

        // Tunggal: tetap pakai nomornya.
        $single = $this->get('/kargans/download-docx?ids='.$ids[0]);
        $single->assertOk();
        $this->assertStringContainsString('kargan_2026', $single->headers->get('Content-Disposition'));
    }
}
