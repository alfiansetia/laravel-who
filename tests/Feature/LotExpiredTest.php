<?php

namespace Tests\Feature;

use App\Services\Odoo\OdooClient;
use Carbon\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LotExpiredTest extends TestCase
{
    public function test_lot_expired_page_renders(): void
    {
        $this->get('/lot-expired')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('LotExpired/Index')
                ->where('title', 'Lot Expired'));
    }

    public function test_lot_expired_api_returns_lots_expiring_within_six_months_grouped_per_location(): void
    {
        $today = Carbon::today();
        $cutoff = $today->copy()->addMonths(6);
        $at = fn (Carbon $date): string => $date->format('Y-m-d').' 00:00:00';

        $quant = fn (array $overrides): array => array_merge([
            'id' => 1,
            'product_id' => [101, '[A001] Produk A'],
            'location_id' => [1, 'CENTER/Stock'],
            'lot_id' => [201, 'LOT-A'],
            'itds_expired' => $at($cutoff),
            'package_id' => false,
            'owner_id' => false,
            'reserved_quantity' => 0,
            'quantity' => 5,
            'product_uom_id' => [1, 'Pcs'],
            'write_date' => $at($today),
            'company_id' => [1, 'Company'],
        ], $overrides);

        $records = [
            // Tepat di cutoff: ikut, dan dua quant lokasi sama dijumlahkan.
            $quant([]),
            $quant(['quantity' => 3]),
            // Lot sama dengan titik di ujung: dibersihkan dari titik lalu
            // digabung dengan LOT-A pada ED + lokasi yang sama.
            $quant(['lot_id' => [299, 'LOT-A.'], 'quantity' => 4]),
            // Varian koma di ujung: ikut dibersihkan dan digabung juga.
            $quant(['lot_id' => [300, 'LOT-A,'], 'quantity' => 6]),
            // Lot sama di lokasi lain: baris terpisah.
            $quant(['location_id' => [2, 'CIBUBUR/Stock'], 'quantity' => 2]),
            // Sudah expired (produk B): ikut, tapi urutan default kode produk
            // sehingga tetap setelah produk A meski ED-nya paling awal.
            // 17:30 UTC = 00:30 Jakarta keesokan harinya, jadi tanggal
            // tampilannya geser satu hari ke depan.
            $quant([
                'product_id' => [102, '[B002] Produk B'],
                'lot_id' => [202, 'LOT-B'],
                'itds_expired' => $today->copy()->subMonths(2)->format('Y-m-d').' 17:30:00',
                'quantity' => 4,
            ]),
            // Lebih dari 6 bulan lagi: dibuang oleh saringan PHP.
            $quant([
                'product_id' => [102, '[B002] Produk B'],
                'lot_id' => [203, 'LOT-C'],
                'itds_expired' => $at($cutoff->copy()->addMonth()),
                'quantity' => 9,
            ]),
            // Tanpa ED: dibuang.
            $quant([
                'product_id' => [102, '[B002] Produk B'],
                'lot_id' => [204, 'LOT-D'],
                'itds_expired' => false,
                'quantity' => 7,
            ]),
        ];

        $capturedDomain = [];
        $odoo = $this->createMock(OdooClient::class);
        $odoo->method('searchRead')->willReturnCallback(
            function (string $model, array $domain = []) use (&$capturedDomain, $records): array {
                $capturedDomain = $domain;

                return ['length' => count($records), 'records' => $records];
            }
        );
        $this->app->instance(OdooClient::class, $odoo);

        $response = $this->getJson('/api/stock/lot-expired?location=center');

        $response->assertOk();

        // Cutoff 6 bulan dihitung dari hari Asia/Jakarta, dikirim ke
        // domain Odoo sebagai akhir hari Jakarta dalam UTC.
        $expectedDomainCutoff = Carbon::today('Asia/Jakarta')->addMonths(6)->endOfDay()->setTimezone('UTC')->format('Y-m-d H:i:s');
        $this->assertContains(
            ['itds_expired', '<=', $expectedDomainCutoff],
            $capturedDomain
        );
        $this->assertContains(['itds_expired', '!=', false], $capturedDomain);

        $rows = collect($response->json('data'));
        $this->assertCount(3, $rows);

        // Urutan default kode produk: A001 (LOT-A) dulu, B002 (LOT-B) terakhir
        // meski ED LOT-B paling awal; di dalam satu kode urut ED.
        $this->assertSame('LOT-A', $rows[0]['lot']);
        $this->assertSame('B002', $rows[2]['code']);
        $this->assertSame('LOT-B', $rows[2]['lot']);
        // 17:30 UTC terkonversi ke 00:30 Jakarta keesokan harinya.
        $this->assertSame($today->copy()->subMonths(2)->addDay()->toDateString(), $rows[2]['expiry_date']);

        // LOT-A. dan LOT-A, tergabung ke LOT-A (titik/koma dibersihkan):
        // CENTER 5+3+4+6.
        $lotA = $rows->where('lot', 'LOT-A')->values();
        $this->assertCount(2, $lotA);
        $this->assertTrue($rows->every(fn (array $row): bool => ! str_contains((string) $row['lot'], '.')
            && ! str_contains((string) $row['lot'], ',')));
        $this->assertSame(
            ['CENTER/Stock' => 18, 'CIBUBUR/Stock' => 2],
            $lotA->mapWithKeys(fn (array $row): array => [$row['location'] => $row['quantity']])->all()
        );
        $this->assertTrue($lotA->every(fn (array $row): bool => $row['expiry_date'] === $cutoff->toDateString()
            && $row['expiry_is_month_only'] === false));
    }

    public function test_lot_expired_api_period_all_returns_lots_with_any_expiry(): void
    {
        $todayJakarta = Carbon::today('Asia/Jakarta');
        $farFuture = $todayJakarta->copy()->addMonths(12);

        $quant = fn (array $overrides): array => array_merge([
            'product_id' => [101, '[A001] Produk A'],
            'location_id' => [1, 'CENTER/Stock'],
            'lot_id' => [201, 'LOT-NEAR'],
            'itds_expired' => $todayJakarta->format('Y-m-d').' 00:00:00',
            'quantity' => 1,
        ], $overrides);

        $records = [
            // Jauh di luar jendela 6 bulan: hanya ikut pada period=all.
            $quant([
                'product_id' => [102, '[B002] Produk B'],
                'lot_id' => [205, 'LOT-FAR'],
                'itds_expired' => $farFuture->format('Y-m-d').' 00:00:00',
                'quantity' => 9,
            ]),
            $quant([]),
            // Tanpa ED: tetap dibuang.
            $quant([
                'product_id' => [102, '[B002] Produk B'],
                'lot_id' => [206, 'LOT-NOED'],
                'itds_expired' => false,
                'quantity' => 7,
            ]),
        ];

        $capturedDomain = [];
        $odoo = $this->createMock(OdooClient::class);
        $odoo->method('searchRead')->willReturnCallback(
            function (string $model, array $domain = []) use (&$capturedDomain, $records): array {
                $capturedDomain = $domain;

                return ['length' => count($records), 'records' => $records];
            }
        );
        $this->app->instance(OdooClient::class, $odoo);

        $response = $this->getJson('/api/stock/lot-expired?location=center&period=all');

        $response->assertOk();

        // Tanpa batas atas: hanya itds_expired != false, tidak ada <=.
        $this->assertContains(['itds_expired', '!=', false], $capturedDomain);
        $this->assertEmpty(array_values(array_filter(
            $capturedDomain,
            fn (mixed $cond): bool => is_array($cond) && ($cond[0] ?? null) === 'itds_expired' && ($cond[1] ?? null) === '<='
        )));

        $rows = collect($response->json('data'));
        $this->assertCount(2, $rows);
        $this->assertSame('A001', $rows[0]['code']);
        $this->assertSame('B002', $rows[1]['code']);
        $this->assertSame('LOT-FAR', $rows[1]['lot']);
        $this->assertSame($farFuture->toDateString(), $rows[1]['expiry_date']);
    }
}
