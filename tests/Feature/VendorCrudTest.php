<?php

namespace Tests\Feature;

use App\Models\Kontak;
use App\Models\Vendor;
use App\Services\VendorOdooServices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VendorCrudTest extends TestCase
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

    public function test_index_json_lists_vendors_with_packs_count(): void
    {
        Vendor::create(['name' => 'PT Vendor A', 'desc' => 'utama']);
        Vendor::create(['name' => 'PT Vendor B']);

        $res = $this->getJson('/vendors?per_page=10');

        $res->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.name', 'PT Vendor A')
            ->assertJsonPath('data.0.packs_count', 0);
        $this->assertSame('utama', Vendor::firstWhere('name', 'PT Vendor A')->desc);
    }

    public function test_store_creates_vendor_with_trimmed_name(): void
    {
        $res = $this->postJson('/vendors', [
            'name' => '  PT Vendor Baru  ',
            'desc' => '  keterangan  ',
        ]);

        $res->assertOk()->assertJsonPath('data.name', 'PT Vendor Baru');
        $this->assertDatabaseHas('vendors', ['name' => 'PT Vendor Baru', 'desc' => 'keterangan']);
    }

    public function test_store_duplicate_name_is_rejected_by_backend_validation(): void
    {
        Vendor::create(['name' => 'PT Vendor A']);

        $res = $this->postJson('/vendors', ['name' => 'PT Vendor A']);

        $res->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->assertDatabaseCount('vendors', 1);
    }

    public function test_store_name_duplicate_after_trim_is_rejected(): void
    {
        Vendor::create(['name' => 'PT Vendor A']);

        $res = $this->postJson('/vendors', ['name' => '  PT Vendor A  ']);

        $res->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->assertDatabaseCount('vendors', 1);
    }

    public function test_update_changes_same_row_not_creates_new_one(): void
    {
        $vendor = Vendor::create(['name' => 'Nama Lama', 'desc' => 'lama']);

        $res = $this->withSession($this->authSession())
            ->putJson('/vendors/'.$vendor->id, [
                'name' => 'Nama Baru',
                'desc' => 'baru',
            ]);

        $res->assertOk()
            ->assertJsonPath('data.id', $vendor->id)
            ->assertJsonPath('data.name', 'Nama Baru');
        $this->assertDatabaseCount('vendors', 1);
        $this->assertDatabaseHas('vendors', ['id' => $vendor->id, 'name' => 'Nama Baru', 'desc' => 'baru']);
        $this->assertDatabaseMissing('vendors', ['name' => 'Nama Lama']);
    }

    public function test_update_to_duplicate_name_is_rejected_and_row_unchanged(): void
    {
        Vendor::create(['name' => 'PT Vendor A']);
        $vendor = Vendor::create(['name' => 'PT Vendor B']);

        $res = $this->withSession($this->authSession())
            ->putJson('/vendors/'.$vendor->id, ['name' => 'PT Vendor A']);

        $res->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->assertSame('PT Vendor B', $vendor->fresh()->name);
    }

    public function test_guest_cannot_update_or_delete_vendor(): void
    {
        $vendor = Vendor::create(['name' => 'PT Vendor A']);

        $this->putJson('/vendors/'.$vendor->id, ['name' => 'PT Lain'])->assertUnauthorized();
        $this->deleteJson('/vendors/'.$vendor->id)->assertUnauthorized();
        $this->assertSame('PT Vendor A', $vendor->fresh()->name);
    }

    public function test_delete_removes_vendor(): void
    {
        $vendor = Vendor::create(['name' => 'PT Vendor A']);

        $this->withSession($this->authSession())
            ->deleteJson('/vendors/'.$vendor->id)
            ->assertOk();

        $this->assertDatabaseMissing('vendors', ['id' => $vendor->id]);
    }

    public function test_destroy_batch_removes_selected_vendors(): void
    {
        $a = Vendor::create(['name' => 'PT Vendor A']);
        $b = Vendor::create(['name' => 'PT Vendor B']);
        $c = Vendor::create(['name' => 'PT Vendor C']);

        $this->withSession($this->authSession())
            ->deleteJson('/vendors', ['ids' => [$a->id, $b->id]])
            ->assertOk()
            ->assertJsonPath('data.deleted_count', 2);

        $this->assertDatabaseMissing('vendors', ['id' => $a->id]);
        $this->assertDatabaseMissing('vendors', ['id' => $b->id]);
        $this->assertDatabaseHas('vendors', ['id' => $c->id]);
    }

    public function test_kontak_index_marks_contacts_that_are_already_vendors(): void
    {
        Kontak::create(['name' => 'PT Sudah Vendor', 'street' => 'Jl. A', 'phone' => '021-1']);
        Kontak::create(['name' => 'PT Belum Vendor', 'street' => 'Jl. B', 'phone' => '021-2']);
        Vendor::create(['name' => 'PT Sudah Vendor']);

        $res = $this->getJson('/kontaks?per_page=10');

        $res->assertOk()
            ->assertJsonPath('data.0.name', 'PT Belum Vendor')
            ->assertJsonPath('data.0.is_vendor', false)
            ->assertJsonPath('data.1.name', 'PT Sudah Vendor')
            ->assertJsonPath('data.1.is_vendor', true);
    }

    public function test_supplier_index_marks_suppliers_that_are_already_vendors(): void
    {
        Vendor::create(['name' => 'PT Supplier A']);
        $this->mock(VendorOdooServices::class, function ($mock) {
            $mock->shouldReceive('getAll')->once()->andReturn([
                'length' => 2,
                'records' => [
                    ['id' => 1, 'display_name' => 'PT Supplier A', 'name' => 'PT Supplier A'],
                    ['id' => 2, 'display_name' => 'PT Supplier B', 'name' => 'PT Supplier B'],
                ],
            ]);
        });

        $res = $this->getJson('/api/vendor-odoo?per_page=10');

        $res->assertOk()
            ->assertJsonPath('data.0.is_vendor', true)
            ->assertJsonPath('data.1.is_vendor', false);
    }
}
