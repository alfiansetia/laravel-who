<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\QcLot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QcLotDuplicateFilterTest extends TestCase
{
    use RefreshDatabase;

    private function qcLot(Product $product, string $lot, string $date = '2026-12-01'): QcLot
    {
        return QcLot::create([
            'product_id' => $product->id,
            'lot_number' => $lot,
            'qc_date' => $date,
            'qc_by' => 'Karim',
        ]);
    }

    private function seedLots(): array
    {
        $productA = Product::create(['code' => 'PA', 'name' => 'Produk A']);
        $productB = Product::create(['code' => 'PB', 'name' => 'Produk B']);

        return [
            'dupProductLotA' => $this->qcLot($productA, 'LOT-1', '2026-12-01'),
            'dupProductLotB' => $this->qcLot($productA, 'LOT-1', '2026-12-02'),
            'dupLotOnly' => $this->qcLot($productB, 'LOT-1', '2026-12-03'),
            'uniqueB' => $this->qcLot($productB, 'LOT-2'),
            'uniqueA' => $this->qcLot($productA, 'LOT-3'),
        ];
    }

    private function responseIds($response): array
    {
        $ids = collect($response->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        sort($ids);

        return $ids;
    }

    public function test_duplicate_lot_filter_returns_every_row_sharing_a_lot_number(): void
    {
        $lots = $this->seedLots();

        $response = $this->getJson('/qc-lots?duplicate=lot')->assertOk();

        $response->assertJsonPath('total', 3);
        $this->assertSame(
            [$lots['dupProductLotA']->id, $lots['dupProductLotB']->id, $lots['dupLotOnly']->id],
            $this->responseIds($response),
        );
    }

    public function test_duplicate_product_lot_filter_returns_only_rows_duplicated_for_the_same_product(): void
    {
        $lots = $this->seedLots();

        $response = $this->getJson('/qc-lots?duplicate=product_lot')->assertOk();

        $response->assertJsonPath('total', 2);
        $this->assertSame(
            [$lots['dupProductLotA']->id, $lots['dupProductLotB']->id],
            $this->responseIds($response),
        );
    }

    public function test_without_duplicate_filter_all_rows_are_returned_and_unknown_value_is_ignored(): void
    {
        $lots = $this->seedLots();
        $allIds = collect($lots)->pluck('id')->all();
        sort($allIds);

        $this->getJson('/qc-lots')->assertOk()
            ->assertJsonPath('total', 5);

        $response = $this->getJson('/qc-lots?duplicate=tidak-valid')->assertOk();

        $response->assertJsonPath('total', 5);
        $this->assertSame($allIds, $this->responseIds($response));
    }
}
