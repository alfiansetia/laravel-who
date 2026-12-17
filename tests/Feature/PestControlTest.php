<?php

namespace Tests\Feature;

use App\Models\PestControl;
use App\Services\PestControlFileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PestControlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('s3');
        config(['filesystems.disks.s3.bucket' => 'test-bucket']);
    }

    /**
     * @return array<string, mixed>
     */
    private function authSession(): array
    {
        return [
            'env_authenticated' => true,
            'env_auth_time' => now(),
            'env_auth_hash' => config('envauth.password'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'date' => '2026-12-17',
            'area' => 'Gudang A',
            'desc' => 'Penyemprotan area gudang',
        ], $overrides);
    }

    public function test_index_page_returns_inertia_response(): void
    {
        $this->get(route('pest_controls.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('PestControl/Index')
                ->where('title', 'Pest Control')
                ->has('filters')
            );
    }

    public function test_index_json_supports_search_and_pagination(): void
    {
        $oldest = PestControl::create($this->payload(['date' => '2026-12-10', 'area' => 'Gudang A']));
        $kantor = PestControl::create($this->payload(['date' => '2026-12-17', 'area' => 'Kantor', 'desc' => 'Pembersihan kantor']));

        $this->getJson('/pest-controls?search=Gudang')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.area', 'Gudang A')
            ->assertJsonPath('data.0.date', '2026-12-10');

        // Urutan terbaru dulu (date desc).
        $this->getJson('/pest-controls?per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.date', '2026-12-17')
            ->assertJsonPath('total_pages', 2)
            ->assertJsonCount(1, 'data');

        // Tanggal sama: id terbaru (desc) muncul pertama.
        $newestSameDate = PestControl::create($this->payload(['date' => '2026-12-17', 'area' => 'Kantor', 'desc' => 'Inspeksi kedua']));

        $this->getJson('/pest-controls')
            ->assertOk()
            ->assertJsonPath('data.0.id', $newestSameDate->id)
            ->assertJsonPath('data.0.date', '2026-12-17')
            ->assertJsonPath('data.1.id', $kantor->id)
            ->assertJsonPath('data.2.id', $oldest->id)
            ->assertJsonPath('data.2.date', '2026-12-10');
    }

    public function test_calendar_json_returns_only_selected_year_sorted_ascending(): void
    {
        PestControl::create($this->payload(['date' => '2025-12-31', 'area' => 'Tahun Lalu']));
        $januariFirst = PestControl::create($this->payload(['date' => '2026-01-05', 'area' => 'Gudang A']));
        $januariSecond = PestControl::create($this->payload(['date' => '2026-01-05', 'area' => 'Kantor']));
        $december = PestControl::create($this->payload(['date' => '2026-12-17', 'area' => 'Gudang B']));
        PestControl::create($this->payload(['date' => '2027-01-01', 'area' => 'Tahun Depan']));

        $this->getJson('/pest-controls/calendar?year=2026')
            ->assertOk()
            ->assertJsonPath('year', 2026)
            ->assertJsonPath('total', 3)
            ->assertJsonPath('data.0.id', $januariFirst->id)
            ->assertJsonPath('data.0.date', '2026-01-05')
            ->assertJsonPath('data.1.id', $januariSecond->id)
            ->assertJsonPath('data.2.id', $december->id)
            ->assertJsonPath('data.2.date', '2026-12-17');
    }

    public function test_calendar_json_supports_search_within_year(): void
    {
        PestControl::create($this->payload(['date' => '2026-01-05', 'area' => 'Gudang A', 'desc' => 'Inspeksi rutin']));
        PestControl::create($this->payload(['date' => '2026-02-10', 'area' => 'Kantor', 'desc' => 'Inspeksi rutin']));
        PestControl::create($this->payload(['date' => '2025-01-05', 'area' => 'Gudang A', 'desc' => 'Inspeksi rutin']));

        $this->getJson('/pest-controls/calendar?year=2026&search=Gudang')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.date', '2026-01-05')
            ->assertJsonPath('data.0.area', 'Gudang A');
    }

    public function test_calendar_json_validates_year(): void
    {
        $this->getJson('/pest-controls/calendar?year=abc')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['year']);

        $this->getJson('/pest-controls/calendar?year=1800')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['year']);
    }

    public function test_home_lists_pest_control_menu(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Home/Index')
                ->where('sections', fn ($sections) => collect($sections)
                    ->flatMap(fn ($section) => $section['menus'])
                    ->contains(fn ($menu) => $menu['title'] === 'Pest Control' && $menu['url'] === route('pest_controls.index')))
            );
    }

    public function test_guest_cannot_create_update_or_delete_pest_control(): void
    {
        $record = PestControl::create($this->payload());

        $this->postJson('/pest-controls', $this->payload())->assertUnauthorized();
        $this->putJson('/pest-controls/'.$record->id, $this->payload())->assertUnauthorized();
        $this->deleteJson('/pest-controls/'.$record->id)->assertUnauthorized();
        $this->deleteJson('/pest-controls', ['ids' => [$record->id]])->assertUnauthorized();
    }

    public function test_store_without_optional_fields_and_attachment(): void
    {
        $this->withSession($this->authSession())
            ->postJson('/pest-controls', ['date' => '2026-12-17'])
            ->assertOk()
            ->assertJsonPath('data.date', '2026-12-17')
            ->assertJsonPath('data.area', null)
            ->assertJsonPath('data.desc', null)
            ->assertJsonPath('data.attachment', null)
            ->assertJsonPath('data.is_pdf', false);

        $this->assertDatabaseHas('pest_controls', [
            'date' => '2026-12-17',
            'area' => null,
            'desc' => null,
            'attachment' => null,
        ]);
    }

    public function test_store_with_pdf_attachment_uploads_to_s3(): void
    {
        $file = UploadedFile::fake()->create('laporan.pdf', 120, 'application/pdf');

        $response = $this->withSession($this->authSession())
            ->postJson('/pest-controls', $this->payload(['attachment' => $file]));

        $response->assertOk()->assertJsonPath('data.is_pdf', true);

        $filename = $response->json('data.attachment');
        $this->assertMatchesRegularExpression('/^17-12-2026_Gudang_A_[A-Z0-9]{5}\.pdf$/', $filename);
        Storage::disk('s3')->assertExists(PestControlFileStorage::PREFIX.$filename);
        $this->assertDatabaseHas('pest_controls', [
            'date' => '2026-12-17',
            'area' => 'Gudang A',
            'attachment' => $filename,
        ]);
    }

    public function test_store_with_attachment_and_null_area_uses_noarea_in_filename(): void
    {
        $file = UploadedFile::fake()->create('bukti.pdf', 120, 'application/pdf');

        $response = $this->withSession($this->authSession())
            ->postJson('/pest-controls', [
                'date' => '2026-11-17',
                'area' => null,
                'attachment' => $file,
            ]);

        $response->assertOk();
        $this->assertMatchesRegularExpression('/^17-11-2026_NOAREA_[A-Z0-9]{5}\.pdf$/', $response->json('data.attachment'));
        Storage::disk('s3')->assertExists(PestControlFileStorage::PREFIX.$response->json('data.attachment'));
    }

    public function test_store_validates_fields_and_attachment_type(): void
    {
        $this->withSession($this->authSession())
            ->postJson('/pest-controls', [
                'date' => '17-12-2026',
                'area' => str_repeat('A', 101),
                'desc' => str_repeat('B', 256),
                'attachment' => UploadedFile::fake()->create('catatan.txt', 10, 'text/plain'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date', 'area', 'desc', 'attachment']);
    }

    public function test_update_without_file_keeps_attachment(): void
    {
        $record = PestControl::create($this->payload(['attachment' => '17-12-2026_Gudang_A_AAAAA.pdf']));

        $this->withSession($this->authSession())
            ->putJson('/pest-controls/'.$record->id, $this->payload(['area' => 'Gudang B', 'desc' => null]))
            ->assertOk()
            ->assertJsonPath('data.area', 'Gudang B')
            ->assertJsonPath('data.attachment', '17-12-2026_Gudang_A_AAAAA.pdf');
    }

    public function test_update_with_new_image_replaces_old_file_on_s3(): void
    {
        $record = PestControl::create($this->payload(['attachment' => '17-12-2026_Gudang_A_AAAAA.pdf']));
        Storage::disk('s3')->put(PestControlFileStorage::PREFIX.$record->attachment, 'pdf lama');

        $file = UploadedFile::fake()->create('foto.jpg', 200, 'image/jpeg');

        $this->withSession($this->authSession())
            ->withHeaders(['Accept' => 'application/json'])
            ->post('/pest-controls/'.$record->id, $this->payload([
                '_method' => 'PUT',
                'area' => 'Gudang B',
                'attachment' => $file,
            ]))
            ->assertOk()
            ->assertJsonPath('data.area', 'Gudang B')
            ->assertJsonPath('data.is_pdf', false);

        $record->refresh();
        $this->assertMatchesRegularExpression('/^17-12-2026_Gudang_B_[A-Z0-9]{5}\.jpg$/', $record->attachment);
        Storage::disk('s3')->assertMissing(PestControlFileStorage::PREFIX.'17-12-2026_Gudang_A_AAAAA.pdf');
        Storage::disk('s3')->assertExists(PestControlFileStorage::PREFIX.$record->attachment);
    }

    public function test_update_can_remove_attachment(): void
    {
        $record = PestControl::create($this->payload(['attachment' => '17-12-2026_Gudang_A_AAAAA.pdf']));
        Storage::disk('s3')->put(PestControlFileStorage::PREFIX.$record->attachment, 'pdf lama');

        $this->withSession($this->authSession())
            ->putJson('/pest-controls/'.$record->id, $this->payload(['remove_attachment' => true]))
            ->assertOk()
            ->assertJsonPath('data.attachment', null);

        Storage::disk('s3')->assertMissing(PestControlFileStorage::PREFIX.'17-12-2026_Gudang_A_AAAAA.pdf');
    }

    public function test_show_streams_attachment_inline(): void
    {
        $record = PestControl::create($this->payload(['attachment' => '17-12-2026_Gudang_A_AAAAA.pdf']));
        Storage::disk('s3')->put(PestControlFileStorage::PREFIX.$record->attachment, '%PDF-1.4 contoh');

        $this->get('/pest-controls/'.$record->id)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertSee('%PDF-1.4 contoh');

        $this->getJson('/pest-controls/'.$record->id)
            ->assertOk()
            ->assertJsonPath('data.id', $record->id)
            ->assertJsonPath('data.attachment', '17-12-2026_Gudang_A_AAAAA.pdf');
    }

    public function test_destroy_deletes_record_and_s3_file(): void
    {
        $record = PestControl::create($this->payload(['attachment' => '17-12-2026_Gudang_A_AAAAA.pdf']));
        Storage::disk('s3')->put(PestControlFileStorage::PREFIX.$record->attachment, 'pdf');

        $this->withSession($this->authSession())
            ->deleteJson('/pest-controls/'.$record->id)
            ->assertOk();

        $this->assertDatabaseMissing('pest_controls', ['id' => $record->id]);
        Storage::disk('s3')->assertMissing(PestControlFileStorage::PREFIX.$record->attachment);
    }

    public function test_destroy_batch_deletes_selected_records_and_files(): void
    {
        $first = PestControl::create($this->payload(['area' => 'Area 1', 'attachment' => '17-12-2026_Area_1_AAAAA.pdf']));
        $second = PestControl::create($this->payload(['area' => 'Area 2', 'attachment' => '17-12-2026_Area_2_BBBBB.pdf']));
        $kept = PestControl::create($this->payload(['area' => 'Area 3']));
        Storage::disk('s3')->put(PestControlFileStorage::PREFIX.$first->attachment, 'pdf 1');
        Storage::disk('s3')->put(PestControlFileStorage::PREFIX.$second->attachment, 'pdf 2');

        $this->withSession($this->authSession())
            ->deleteJson('/pest-controls', ['ids' => [$first->id, $second->id]])
            ->assertOk()
            ->assertJsonPath('data.deleted_count', 2);

        $this->assertDatabaseMissing('pest_controls', ['id' => $first->id]);
        $this->assertDatabaseMissing('pest_controls', ['id' => $second->id]);
        $this->assertDatabaseHas('pest_controls', ['id' => $kept->id]);
        Storage::disk('s3')->assertMissing(PestControlFileStorage::PREFIX.$first->attachment);
        Storage::disk('s3')->assertMissing(PestControlFileStorage::PREFIX.$second->attachment);
    }
}
