<?php

namespace Tests\Feature;

use App\Models\KarganUnit;
use App\Models\Product;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class KarganUnitTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_creates_unit_with_items(): void
    {
        $vendor = Vendor::create(['name' => 'Vendor A']);
        $product = Product::create(['code' => 'P001', 'name' => 'Produk Panjang Sekali Namanya Untuk Coba Wrap']);

        $res = $this->postJson('/kargan-units', [
            'vendor_id' => $vendor->id,
            'product_id' => $product->id,
            'masa' => 2,
            'sns' => ['SN-001', 'SN-002'],
        ]);

        $res->assertOk();
        $this->assertDatabaseHas('kargan_units', ['vendor_id' => $vendor->id, 'product_id' => $product->id, 'masa' => 2]);
        // Duplikat + kosong dibersihkan saat sync.
        $this->assertSame(2, KarganUnit::first()->items()->count());

        // Update dengan SN ber-spasi tetap tersimpan rapi (trim + unique).
        $unit = KarganUnit::first();
        $res = $this->putJson('/kargan-units/'.$unit->id, [
            'vendor_id' => $vendor->id,
            'product_id' => $product->id,
            'masa' => 3,
            'sns' => [' SN-001 ', 'SN-003'],
        ]);
        $res->assertOk();
        $this->assertSame(['SN-001', 'SN-003'], $unit->fresh()->items()->pluck('sn')->all());
    }

    public function test_store_header_only_without_items(): void
    {
        $product = Product::create(['code' => 'P000', 'name' => 'Produk D']);

        $res = $this->postJson('/kargan-units', [
            'product_id' => $product->id,
            'masa' => 1,
        ]);

        $res->assertOk();
        $unit = KarganUnit::first();
        $this->assertNotNull($unit);
        $this->assertSame(0, $unit->items()->count());
    }

    public function test_store_web_redirects_to_edit(): void
    {
        $product = Product::create(['code' => 'P009', 'name' => 'Produk E']);

        $res = $this->post('/kargan-units', [
            'product_id' => $product->id,
            'masa' => 1,
        ]);

        $unit = KarganUnit::first();
        $res->assertRedirect('/kargan-units/'.$unit->id.'/edit');
    }

    public function test_store_rejects_duplicate_sn_in_payload(): void
    {
        $product = Product::create(['code' => 'P002', 'name' => 'Produk B']);

        $res = $this->postJson('/kargan-units', [
            'product_id' => $product->id,
            'sns' => ['SN-X', 'SN-X'],
        ]);

        $res->assertStatus(422);
    }

    public function test_items_store_adds_and_skips_existing(): void
    {
        $product = Product::create(['code' => 'P010', 'name' => 'Produk F']);
        $unit = KarganUnit::create(['product_id' => $product->id, 'masa' => 1]);
        $unit->items()->create(['sn' => 'SN-OLD']);

        $res = $this->postJson('/kargan-units/'.$unit->id.'/items', [
            'sns' => ['SN-OLD', 'SN-NEW-1', 'SN-NEW-2'],
        ]);

        $res->assertOk();
        $res->assertJsonPath('data.added', 2);
        $res->assertJsonPath('data.skipped', 1);
        $this->assertSame(['SN-NEW-1', 'SN-NEW-2', 'SN-OLD'], $unit->fresh()->items()->pluck('sn')->sort()->values()->all());
    }

    public function test_items_store_rejects_intra_payload_duplicates(): void
    {
        $product = Product::create(['code' => 'P011', 'name' => 'Produk G']);
        $unit = KarganUnit::create(['product_id' => $product->id, 'masa' => 1]);

        $res = $this->postJson('/kargan-units/'.$unit->id.'/items', [
            'sns' => ['SN-DUP', 'SN-DUP'],
        ]);

        $res->assertStatus(422);
        $this->assertSame(0, $unit->fresh()->items()->count());
    }

    public function test_items_destroy_removes_single_sn(): void
    {
        $product = Product::create(['code' => 'P012', 'name' => 'Produk H']);
        $unit = KarganUnit::create(['product_id' => $product->id, 'masa' => 1]);
        $item = $unit->items()->create(['sn' => 'SN-DEL']);
        $other = KarganUnit::create(['product_id' => $product->id, 'masa' => 1])->items()->create(['sn' => 'SN-OTHER']);

        $this->deleteJson('/kargan-units/'.$unit->id.'/items/'.$item->id)->assertOk();
        $this->assertSame(0, $unit->fresh()->items()->count());

        // Item milik unit lain tidak bisa dihapus lewat unit ini.
        $this->deleteJson('/kargan-units/'.$unit->id.'/items/'.$other->id)->assertStatus(404);
    }

    public function test_items_destroy_all_clears_only_own_unit(): void
    {
        $product = Product::create(['code' => 'P016', 'name' => 'Produk L']);
        $unit = KarganUnit::create(['product_id' => $product->id, 'masa' => 1]);
        $unit->items()->create(['sn' => 'SN-A']);
        $unit->items()->create(['sn' => 'SN-B']);
        $other = KarganUnit::create(['product_id' => $product->id, 'masa' => 1]);
        $other->items()->create(['sn' => 'SN-C']);

        $res = $this->deleteJson('/kargan-units/'.$unit->id.'/items');

        $res->assertOk();
        $res->assertJsonPath('data.deleted_count', 2);
        $this->assertSame(0, $unit->fresh()->items()->count());
        $this->assertSame(1, $other->fresh()->items()->count());
    }

    public function test_store_rejects_sn_taken_by_other_unit(): void
    {
        $product = Product::create(['code' => 'P013', 'name' => 'Produk I']);
        $other = KarganUnit::create(['product_id' => $product->id, 'masa' => 1]);
        $other->items()->create(['sn' => 'SN-MILIK-ORANG']);

        $res = $this->postJson('/kargan-units', [
            'product_id' => $product->id,
            'sns' => ['SN-MILIK-ORANG', 'SN-BARU'],
        ]);

        $res->assertStatus(422);
        $res->assertJsonPath('errors.sns.0', fn ($msg) => str_contains($msg, 'SN-MILIK-ORANG'));
        $this->assertSame(1, KarganUnit::count());
    }

    public function test_update_rejects_sn_taken_by_other_unit_but_keeps_own(): void
    {
        $product = Product::create(['code' => 'P014', 'name' => 'Produk J']);
        $unit = KarganUnit::create(['product_id' => $product->id, 'masa' => 1]);
        $unit->items()->create(['sn' => 'SN-SAYA']);
        $other = KarganUnit::create(['product_id' => $product->id, 'masa' => 1]);
        $other->items()->create(['sn' => 'SN-ORANG']);

        // SN sendiri boleh dipertahankan.
        $this->putJson('/kargan-units/'.$unit->id, [
            'product_id' => $product->id,
            'sns' => ['SN-SAYA', 'SN-BARU-2'],
        ])->assertOk();

        // SN milik unit lain ditolak.
        $this->putJson('/kargan-units/'.$unit->id, [
            'product_id' => $product->id,
            'sns' => ['SN-SAYA', 'SN-ORANG'],
        ])->assertStatus(422);
    }

    public function test_items_store_skips_sn_taken_by_other_unit(): void
    {
        $product = Product::create(['code' => 'P015', 'name' => 'Produk K']);
        $unit = KarganUnit::create(['product_id' => $product->id, 'masa' => 1]);
        $other = KarganUnit::create(['product_id' => $product->id, 'masa' => 1]);
        $other->items()->create(['sn' => 'SN-ORANG-2']);

        $res = $this->postJson('/kargan-units/'.$unit->id.'/items', [
            'sns' => ['SN-ORANG-2', 'SN-FRESH'],
        ]);

        $res->assertOk();
        $res->assertJsonPath('data.added', 1);
        $res->assertJsonPath('data.taken.SN-ORANG-2', fn ($owner) => str_contains($owner, "unit #{$other->id}"));
        $this->assertSame(['SN-FRESH'], $unit->fresh()->items()->pluck('sn')->all());
    }

    public function test_items_update_single_sn_inline(): void
    {
        $product = Product::create(['code' => 'P017', 'name' => 'Produk M']);
        $unit = KarganUnit::create(['product_id' => $product->id, 'masa' => 1]);
        $item = $unit->items()->create(['sn' => 'SN-LAMA']);
        $other = KarganUnit::create(['product_id' => $product->id, 'masa' => 1]);
        $other->items()->create(['sn' => 'SN-ORANG-3']);

        // Ubah ke SN baru → tersimpan.
        $this->putJson('/kargan-units/'.$unit->id.'/items/'.$item->id, ['sn' => ' SN-BARU-3 '])
            ->assertOk()
            ->assertJsonPath('data.sn', 'SN-BARU-3');

        // Ubah ke SN milik unit lain → 422.
        $this->putJson('/kargan-units/'.$unit->id.'/items/'.$item->id, ['sn' => 'SN-ORANG-3'])
            ->assertStatus(422);

        // Ubah ke SN kembar dalam unit sendiri → 422.
        $unit->items()->create(['sn' => 'SN-KEMBAR']);
        $this->putJson('/kargan-units/'.$unit->id.'/items/'.$item->id, ['sn' => 'SN-KEMBAR'])
            ->assertStatus(422);

        // Item milik unit lain tidak bisa diubah lewat unit ini.
        $this->putJson('/kargan-units/'.$unit->id.'/items/'.$other->items()->first()->id, ['sn' => 'SN-X'])
            ->assertStatus(404);
    }

    public function test_index_filters_by_product_and_sn(): void
    {
        $productA = Product::create(['code' => 'P100', 'name' => 'Alpha']);
        $productB = Product::create(['code' => 'P200', 'name' => 'Beta']);
        $unitA = KarganUnit::create(['product_id' => $productA->id, 'masa' => 1]);
        $unitA->items()->create(['sn' => 'SN-ALPHA-1']);
        $unitB = KarganUnit::create(['product_id' => $productB->id, 'masa' => 1]);
        $unitB->items()->create(['sn' => 'SN-BETA-1']);

        $this->getJson('/kargan-units?product=Alpha')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product.code', 'P100');

        $this->getJson('/kargan-units?sn=SN-BETA-1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product.code', 'P200');

        $this->getJson('/kargan-units?product=Alpha&sn=SN-BETA-1')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_download_with_items_filter_returns_only_selected(): void
    {
        $vendor = Vendor::create(['name' => 'Vendor C']);
        $product = Product::create(['code' => 'P004', 'name' => 'Produk D']);
        $unit = KarganUnit::create(['vendor_id' => $vendor->id, 'product_id' => $product->id, 'masa' => 1]);
        $a = $unit->items()->create(['sn' => 'SN-PILIH-A']);
        $unit->items()->create(['sn' => 'SN-LAIN-B']);

        $res = $this->get('/kargan-units/'.$unit->id.'/download?items='.$a->id);

        $res->assertOk();
        $file = $res->getFile()->getPathname();
        $zip = new ZipArchive;
        $zip->open($file);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        $this->assertStringContainsString('SN-PILIH-A', $xml);
        $this->assertStringNotContainsString('SN-LAIN-B', $xml);

        $this->get('/kargan-units/'.$unit->id.'/download?items=999999')
            ->assertRedirect();
    }

    public function test_download_post_with_items_body(): void
    {
        $product = Product::create(['code' => 'P005', 'name' => 'Produk E']);
        $unit = KarganUnit::create(['product_id' => $product->id, 'masa' => 1]);
        $a = $unit->items()->create(['sn' => 'SN-POST-A']);
        $b = $unit->items()->create(['sn' => 'SN-POST-B']);

        // Pilihan dikirim via body (URL tidak kepanjangan kalau ratusan).
        $res = $this->postJson('/kargan-units/'.$unit->id.'/download', ['items' => [$a->id, $b->id]]);

        $res->assertOk();
        $this->assertStringContainsString('wordprocessingml', $res->headers->get('Content-Type'));

        // ID tak dikenal via JSON → 404 JSON, bukan redirect.
        $this->postJson('/kargan-units/'.$unit->id.'/download', ['items' => [999999]])
            ->assertStatus(404);
    }

    public function test_same_sn_allowed_across_different_products(): void
    {
        $productA = Product::create(['code' => 'PX-A', 'name' => 'Produk XA']);
        $productB = Product::create(['code' => 'PX-B', 'name' => 'Produk XB']);
        $unitA = KarganUnit::create(['product_id' => $productA->id, 'masa' => 1]);
        $unitA->items()->create(['sn' => 'SN-SAMA']);
        $unitA->items()->create(['sn' => 'SN-HANYA-A']);
        $unitA->items()->create(['sn' => 'SN-KHUSUS-A']);

        // Unit baru produk beda dengan SN sama → OK.
        $this->postJson('/kargan-units', [
            'product_id' => $productB->id,
            'sns' => ['SN-SAMA'],
        ])->assertOk();

        // Bulk-add SN yang cuma ada di produk A ke unit produk B → ditambahkan.
        $unitB2 = KarganUnit::create(['product_id' => $productB->id, 'masa' => 1]);
        $this->postJson('/kargan-units/'.$unitB2->id.'/items', [
            'sns' => ['SN-HANYA-A'],
        ])->assertOk()->assertJsonPath('data.added', 1);

        // Inline-edit ke SN yang dipakai produk lain → OK.
        $item = $unitB2->items()->create(['sn' => 'SN-TEMP']);
        $this->putJson('/kargan-units/'.$unitB2->id.'/items/'.$item->id, ['sn' => 'SN-KHUSUS-A'])
            ->assertOk()
            ->assertJsonPath('data.sn', 'SN-KHUSUS-A');
    }

    public function test_update_change_product_validates_against_new_product(): void
    {
        $productA = Product::create(['code' => 'PY-A', 'name' => 'Produk YA']);
        $productB = Product::create(['code' => 'PY-B', 'name' => 'Produk YB']);
        $productC = Product::create(['code' => 'PY-C', 'name' => 'Produk YC']);
        $unitX = KarganUnit::create(['product_id' => $productA->id, 'masa' => 1]);
        $unitX->items()->create(['sn' => 'SN-PINDAH']);
        $unitY = KarganUnit::create(['product_id' => $productB->id, 'masa' => 1]);
        $unitY->items()->create(['sn' => 'SN-PINDAH']);

        // Pindah ke produk yang SN-nya sudah dipakai → 422 (tanpa kirim sns).
        $this->putJson('/kargan-units/'.$unitX->id, [
            'product_id' => $productB->id,
        ])->assertStatus(422);

        // Pindah ke produk yang SN-nya bebas → OK.
        $this->putJson('/kargan-units/'.$unitX->id, [
            'product_id' => $productC->id,
        ])->assertOk();
        $this->assertSame($productC->id, $unitX->fresh()->product_id);
    }

    public function test_print_returns_html_cards_with_items_filter(): void
    {
        $vendor = Vendor::create(['name' => 'Vendor Print']);
        $product = Product::create(['code' => 'PPR', 'name' => 'Produk Print']);
        $unit = KarganUnit::create(['vendor_id' => $vendor->id, 'product_id' => $product->id, 'masa' => 2]);
        $a = $unit->items()->create(['sn' => 'SN-PRINT-A']);
        $unit->items()->create(['sn' => 'SN-PRINT-B']);

        $res = $this->get('/kargan-units/'.$unit->id.'/print');
        $res->assertOk();
        $this->assertStringContainsString('text/html', $res->headers->get('Content-Type'));
        $html = $res->getContent();
        $this->assertStringContainsString('SN-PRINT-A', $html);
        $this->assertStringContainsString('SN-PRINT-B', $html);
        $this->assertStringContainsString('Vendor Print', $html);
        $this->assertStringContainsString('[PPR] Produk Print', $html);
        $this->assertStringContainsString('2 Tahun', $html);

        // Filter 1 SN → kartu lain tidak ikut.
        $filtered = $this->get('/kargan-units/'.$unit->id.'/print?items='.$a->id);
        $filtered->assertOk();
        $this->assertStringContainsString('SN-PRINT-A', $filtered->getContent());
        $this->assertStringNotContainsString('SN-PRINT-B', $filtered->getContent());

        // Unit tanpa SN → redirect (web) / 404 (json).
        $empty = KarganUnit::create(['product_id' => $product->id, 'masa' => 1]);
        $this->get('/kargan-units/'.$empty->id.'/print')->assertRedirect();
        $this->getJson('/kargan-units/'.$empty->id.'/print')->assertStatus(404);
    }

    public function test_download_merges_one_page_per_sn_with_values(): void
    {
        $vendor = Vendor::create(['name' => 'Vendor B']);
        $product = Product::create(['code' => 'P003', 'name' => 'Produk C']);
        $unit = KarganUnit::create(['vendor_id' => $vendor->id, 'product_id' => $product->id, 'masa' => 1]);
        $unit->items()->create(['sn' => 'SN-A1']);
        $unit->items()->create(['sn' => 'SN-A2']);

        $res = $this->get('/kargan-units/'.$unit->id.'/download');

        $res->assertOk();
        $this->assertStringContainsString('vnd.openxmlformats-officedocument.wordprocessingml.document', $res->headers->get('Content-Type'));

        $file = $res->getFile()->getPathname();
        $zip = new ZipArchive;
        $zip->open($file);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        // Semua SN terisi, tidak ada placeholder sisa.
        $this->assertStringContainsString('SN-A1', $xml);
        $this->assertStringContainsString('SN-A2', $xml);
        $this->assertStringContainsString('Vendor B', $xml);
        $this->assertStringContainsString('1 Tahun', $xml);
        $this->assertStringNotContainsString('${', $xml);
    }
}
