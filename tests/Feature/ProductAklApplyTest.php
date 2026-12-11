<?php

namespace Tests\Feature;

use App\Models\IzinEdar;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductAklApplyTest extends TestCase
{
    use RefreshDatabase;

    private function authSession(): array
    {
        return [
            'env_authenticated' => true,
            'env_auth_time' => now(),
            'env_auth_hash' => config('envauth.password'),
        ];
    }

    public function test_guest_cannot_apply_or_check_akl(): void
    {
        $this->postJson('/api/product-akl/apply', [
            'items' => [['code' => 'BRG001', 'akl' => 'AKL 1', 'akl_exp' => '2030-01-01']],
        ])->assertUnauthorized();
        $this->postJson('/api/product-akl/check-izin-edar', [
            'items' => [['code' => 'BRG001']],
        ])->assertUnauthorized();
    }

    public function test_apply_updates_akl_and_exp_in_db(): void
    {
        Product::create(['code' => 'BRG001', 'name' => 'Barang 1', 'akl' => null, 'akl_exp' => null]);

        $this->withSession($this->authSession())
            ->postJson('/api/product-akl/apply', [
                'items' => [['code' => 'BRG001', 'akl' => 'AKL 123', 'akl_exp' => '2030-12-04']],
            ])
            ->assertOk()
            ->assertJsonPath('data.applied_count', 1);

        $this->assertDatabaseHas('products', [
            'code' => 'BRG001',
            'akl' => 'AKL 123',
            'akl_exp' => '2030-12-04',
        ]);
    }

    public function test_check_suggests_newer_exp_only(): void
    {
        Product::create(['code' => 'BRG001', 'name' => 'Barang 1', 'akl' => 'AKL 123', 'akl_exp' => '2025-01-01']);
        Product::create(['code' => 'BRG002', 'name' => 'Barang 2', 'akl' => 'AKL 456', 'akl_exp' => '2030-12-04']);
        IzinEdar::create(['kategori' => 'AKL', 'nomor_izin_edar' => 'AKL 123', 'merk' => 'M1', 'pendaftar' => 'P1', 'tgl_exp' => '2030-12-04']);
        IzinEdar::create(['kategori' => 'AKL', 'nomor_izin_edar' => 'AKL 456', 'merk' => 'M2', 'pendaftar' => 'P2', 'tgl_exp' => '2030-12-04']);

        $res = $this->withSession($this->authSession())
            ->postJson('/api/product-akl/check-izin-edar', [
                'items' => [
                    ['code' => 'BRG001', 'akl' => 'AKL 123', 'akl_exp' => '2025-01-01'],
                    ['code' => 'BRG002', 'akl' => 'AKL 456', 'akl_exp' => '2030-12-04'],
                ],
            ])
            ->assertOk();

        $results = collect($res->json('data.results'))->keyBy('code');
        $this->assertTrue($results['BRG001']['should_update']);
        $this->assertSame('2030-12-04', $results['BRG001']['izin_exp_max']);
        $this->assertFalse($results['BRG002']['should_update']);
    }
}
