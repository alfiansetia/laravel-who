<?php

namespace Tests\Feature;

use App\Models\Kargan;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class KarganMasaTest extends TestCase
{
    use RefreshDatabase;

    private function payload(Product $product, array $overrides = []): array
    {
        return array_merge([
            'product_id' => $product->id,
            'date' => '2026-12-17',
            'number' => '001/XII/2026',
            'sn' => 'SN-001',
            'pic' => 'Karim Ash Shidik',
        ], $overrides);
    }

    public function test_store_saves_custom_masa_from_form(): void
    {
        $product = Product::create(['code' => 'PK1', 'name' => 'Produk K1']);

        $this->postJson('/kargans', $this->payload($product, ['masa' => '2 Tahun ( Unit Utama )']))
            ->assertOk()
            ->assertJsonPath('data.masa', '2 Tahun ( Unit Utama )');

        $this->assertDatabaseHas('kargans', ['masa' => '2 Tahun ( Unit Utama )']);
    }

    public function test_store_without_masa_stores_null(): void
    {
        $product = Product::create(['code' => 'PK2', 'name' => 'Produk K2']);

        // Form create sudah auto-terisi default, jadi request tanpa masa
        // (atau dikosongkan user) tersimpan null, bukan default.
        $this->postJson('/kargans', $this->payload($product))
            ->assertOk()
            ->assertJsonPath('data.masa', null);

        $this->assertDatabaseHas('kargans', ['masa' => null]);

        $this->postJson('/kargans', $this->payload($product, [
            'number' => '003/XII/2026',
            'masa' => '',
        ]))->assertOk()->assertJsonPath('data.masa', null);
        $this->assertSame(2, Kargan::whereNull('masa')->count());
    }

    public function test_update_saves_custom_masa_and_empty_stores_null(): void
    {
        $product = Product::create(['code' => 'PK3', 'name' => 'Produk K3']);
        $kargan = Kargan::create($this->payload($product, ['masa' => '1 Tahun ( Unit Utama )']));

        $this->putJson('/kargans/'.$kargan->id, $this->payload($product, [
            'number' => '002/XII/2026',
            'masa' => '3 Tahun',
        ]))->assertOk()->assertJsonPath('data.masa', '3 Tahun');
        $this->assertSame('3 Tahun', $kargan->fresh()->masa);

        $this->putJson('/kargans/'.$kargan->id, $this->payload($product, [
            'number' => '002/XII/2026',
            'masa' => '',
        ]))->assertOk()->assertJsonPath('data.masa', null);
        $this->assertNull($kargan->fresh()->masa);
    }

    public function test_create_page_receives_default_masa_but_edit_shows_stored_value(): void
    {
        $product = Product::create(['code' => 'PK4', 'name' => 'Produk K4']);
        $kargan = Kargan::create($this->payload($product, ['masa' => null]));

        $this->get('/kargans/create')->assertInertia(fn (Assert $page) => $page
            ->component('Kargan/Create')
            ->where('defaultMasa', '1 Tahun ( Unit Utama )')
        );

        // Edit tidak mengisi ulang default: masa kosong di DB tampil kosong.
        $this->get('/kargans/'.$kargan->id.'/edit')->assertInertia(fn (Assert $page) => $page
            ->component('Kargan/Edit')
            ->where('record.masa', null)
            ->missing('defaultMasa')
        );
    }
}
