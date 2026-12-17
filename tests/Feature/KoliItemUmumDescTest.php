<?php

namespace Tests\Feature;

use App\Models\AlamatBaru;
use App\Models\Koli;
use App\Models\KoliItem;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KoliItemUmumDescTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: Koli, 1: Product, 2: Product}
     */
    private function makeKoliAndProducts(): array
    {
        $alamatBaru = AlamatBaru::create([
            'tujuan' => 'RS Test',
            'alamat' => 'Jl. Test No. 1',
            'do' => 'CENT/OUT/1',
        ]);

        $koli = Koli::create([
            'alamat_baru_id' => $alamatBaru->id,
            'urutan' => '1',
        ]);

        $umum = Product::create(['code' => '0', 'name' => 'Umum - Printing']);
        $normal = Product::create(['code' => 'P001', 'name' => 'Produk Biasa']);

        return [$koli, $umum, $normal];
    }

    public function test_store_code_0_without_desc_is_rejected(): void
    {
        [$koli, $umum] = $this->makeKoliAndProducts();

        $res = $this->postJson('/koli-item', [
            'koli_id' => $koli->id,
            'product_id' => $umum->id,
            'qty' => '1 Ea',
            'desc' => '   ',
        ]);

        $res->assertUnprocessable()
            ->assertJsonValidationErrors(['desc'])
            ->assertJsonPath('errors.desc.0', 'Deskripsi wajib diisi untuk produk Umum (code 0).');
        $this->assertDatabaseCount('koli_items', 0);
    }

    public function test_store_code_0_with_desc_is_created(): void
    {
        [$koli, $umum] = $this->makeKoliAndProducts();

        $res = $this->postJson('/koli-item', [
            'koli_id' => $koli->id,
            'product_id' => $umum->id,
            'qty' => '1 Ea',
            'desc' => 'Iphone 13',
        ]);

        $res->assertOk();
        $this->assertDatabaseHas('koli_items', [
            'koli_id' => $koli->id,
            'product_id' => $umum->id,
            'desc' => 'Iphone 13',
        ]);
    }

    public function test_store_normal_product_without_desc_is_created(): void
    {
        [$koli, $umum, $normal] = $this->makeKoliAndProducts();

        $res = $this->postJson('/koli-item', [
            'koli_id' => $koli->id,
            'product_id' => $normal->id,
            'qty' => '1 Ea',
        ]);

        $res->assertOk();
        $this->assertDatabaseHas('koli_items', [
            'koli_id' => $koli->id,
            'product_id' => $normal->id,
        ]);
    }

    public function test_update_code_0_clearing_desc_is_rejected(): void
    {
        [$koli, $umum] = $this->makeKoliAndProducts();
        $item = KoliItem::create([
            'koli_id' => $koli->id,
            'product_id' => $umum->id,
            'qty' => '1 Ea',
            'desc' => 'Iphone 13',
        ]);

        $res = $this->putJson('/koli-item/'.$item->id, [
            'qty' => '2 Ea',
            'desc' => '',
        ]);

        $res->assertUnprocessable()
            ->assertJsonValidationErrors(['desc'])
            ->assertJsonPath('errors.desc.0', 'Deskripsi wajib diisi untuk produk Umum (code 0).');
        $this->assertSame('Iphone 13', $item->fresh()->desc);
    }

    public function test_update_normal_product_without_desc_is_saved(): void
    {
        [$koli, $umum, $normal] = $this->makeKoliAndProducts();
        $item = KoliItem::create([
            'koli_id' => $koli->id,
            'product_id' => $normal->id,
            'qty' => '1 Ea',
            'desc' => 'catatan lama',
        ]);

        $res = $this->putJson('/koli-item/'.$item->id, [
            'qty' => '3 Ea',
            'desc' => '',
        ]);

        $res->assertOk();
        $this->assertSame('3 Ea', $item->fresh()->qty);
        $this->assertEmpty($item->fresh()->desc);
    }
}
