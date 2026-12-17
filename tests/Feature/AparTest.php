<?php

namespace Tests\Feature;

use App\Models\Apar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AparTest extends TestCase
{
    use RefreshDatabase;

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
            'area' => 'Gudang A',
            'jadwal' => '2026-12-20',
            'masa' => 1,
            'isi' => 3,
            'jenis' => 'Powder',
            'desc' => 'APAR dekat pintu masuk',
        ], $overrides);
    }

    public function test_index_page_returns_inertia_response(): void
    {
        $response = $this->get(route('apars.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Apar/Index')
            ->where('title', 'APAR')
            ->has('filters')
        );
    }

    public function test_index_json_supports_search_and_pagination(): void
    {
        Apar::create($this->payload(['area' => 'Gudang A']));
        Apar::create($this->payload(['area' => 'Kantor', 'jenis' => 'CO2']));

        $this->getJson('/apars?search=Gudang')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.area', 'Gudang A')
            ->assertJsonPath('data.0.jadwal', '2026-12-20');

        $this->getJson('/apars?per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('page', 2)
            ->assertJsonPath('total_pages', 2)
            ->assertJsonCount(1, 'data');
    }

    public function test_home_lists_apar_menu(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Home/Index')
                ->where('sections', fn ($sections) => collect($sections)
                    ->flatMap(fn ($section) => $section['menus'])
                    ->contains(fn ($menu) => $menu['title'] === 'APAR' && $menu['url'] === route('apars.index')))
            );
    }

    public function test_guest_cannot_create_update_or_delete_apar(): void
    {
        $apar = Apar::create($this->payload());

        $this->postJson('/apars', $this->payload())->assertUnauthorized();
        $this->postJson('/apars/'.$apar->id.'/duplicate')->assertUnauthorized();
        $this->putJson('/apars/'.$apar->id, $this->payload())->assertUnauthorized();
        $this->deleteJson('/apars/'.$apar->id)->assertUnauthorized();
        $this->deleteJson('/apars', ['ids' => [$apar->id]])->assertUnauthorized();
    }

    public function test_store_creates_apar(): void
    {
        $response = $this->withSession($this->authSession())
            ->postJson('/apars', $this->payload());

        $response->assertOk()
            ->assertJsonPath('data.area', 'Gudang A')
            ->assertJsonPath('data.jadwal', '2026-12-20')
            ->assertJsonPath('data.masa', 1)
            ->assertJsonPath('data.expired', '2027-01-20')
            ->assertJsonPath('data.isi', 3);

        $this->assertDatabaseHas('apars', [
            'area' => 'Gudang A',
            'jadwal' => '2026-12-20',
            'masa' => 1,
            'isi' => 3,
            'jenis' => 'Powder',
            'desc' => 'APAR dekat pintu masuk',
        ]);
    }

    public function test_store_uses_defaults_for_optional_fields(): void
    {
        $response = $this->withSession($this->authSession())
            ->postJson('/apars', [
                'area' => 'Gudang C',
                'jadwal' => '2026-12-21',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.area', 'Gudang C')
            ->assertJsonPath('data.masa', 0)
            ->assertJsonPath('data.expired', '2026-12-21')
            ->assertJsonPath('data.isi', 0)
            ->assertJsonPath('data.jenis', null)
            ->assertJsonPath('data.desc', null);

        $this->assertDatabaseHas('apars', [
            'area' => 'Gudang C',
            'jadwal' => '2026-12-21',
            'masa' => 0,
            'isi' => 0,
            'jenis' => null,
            'desc' => null,
        ]);
    }

    public function test_store_validates_fields(): void
    {
        $this->withSession($this->authSession())
            ->postJson('/apars', [
                'area' => str_repeat('A', 51),
                'jadwal' => '20-12-2026',
                'masa' => -1,
                'isi' => -1,
                'jenis' => str_repeat('B', 51),
                'desc' => str_repeat('C', 256),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['area', 'jadwal', 'masa', 'isi', 'jenis', 'desc']);
    }

    public function test_update_and_delete_apar(): void
    {
        $apar = Apar::create($this->payload());

        $this->withSession($this->authSession())
            ->putJson('/apars/'.$apar->id, $this->payload([
                'area' => 'Gudang B',
                'jadwal' => '2027-01-05',
                'masa' => 2,
                'isi' => 5,
                'jenis' => 'CO2',
                'desc' => null,
            ]))
            ->assertOk()
            ->assertJsonPath('data.area', 'Gudang B')
            ->assertJsonPath('data.jadwal', '2027-01-05')
            ->assertJsonPath('data.desc', null);

        $this->assertDatabaseHas('apars', [
            'id' => $apar->id,
            'area' => 'Gudang B',
            'jadwal' => '2027-01-05',
            'masa' => 2,
            'isi' => 5,
            'jenis' => 'CO2',
            'desc' => null,
        ]);

        $this->withSession($this->authSession())
            ->deleteJson('/apars/'.$apar->id)
            ->assertOk();

        $this->assertDatabaseMissing('apars', ['id' => $apar->id]);
    }

    public function test_duplicate_apar_creates_a_copy(): void
    {
        $apar = Apar::create($this->payload());

        $response = $this->withSession($this->authSession())
            ->postJson('/apars/'.$apar->id.'/duplicate');

        $response->assertOk()
            ->assertJsonPath('data.area', 'Gudang A')
            ->assertJsonPath('data.jadwal', '2026-12-20')
            ->assertJsonPath('data.masa', 1)
            ->assertJsonPath('data.expired', '2027-01-20')
            ->assertJsonPath('data.isi', 3)
            ->assertJsonPath('data.jenis', 'Powder')
            ->assertJsonPath('data.desc', 'APAR dekat pintu masuk');

        $this->assertNotSame($apar->id, $response->json('data.id'));
        $this->assertSame(2, Apar::count());
        $this->assertDatabaseHas('apars', [
            'id' => $response->json('data.id'),
            'area' => 'Gudang A',
            'jadwal' => '2026-12-20',
            'masa' => 1,
            'isi' => 3,
            'jenis' => 'Powder',
            'desc' => 'APAR dekat pintu masuk',
        ]);
    }

    public function test_destroy_batch_deletes_selected_apars(): void
    {
        $first = Apar::create($this->payload(['area' => 'Area 1']));
        $second = Apar::create($this->payload(['area' => 'Area 2']));
        $kept = Apar::create($this->payload(['area' => 'Area 3']));

        $this->withSession($this->authSession())
            ->deleteJson('/apars', ['ids' => [$first->id, $second->id]])
            ->assertOk()
            ->assertJsonPath('data.deleted_count', 2);

        $this->assertDatabaseMissing('apars', ['id' => $first->id]);
        $this->assertDatabaseMissing('apars', ['id' => $second->id]);
        $this->assertDatabaseHas('apars', ['id' => $kept->id]);
    }

    public function test_print_page_renders_template_with_monthly_check_rows(): void
    {
        $apar = Apar::create($this->payload([
            'area' => 'Gudang C01',
            'jadwal' => '2026-11-17',
            'masa' => 24,
        ]));

        $response = $this->get(route('apars.print', $apar));

        $response->assertOk()
            ->assertSee('FORM PEMERIKSAAN ALAT PEMADAM API RINGAN (APAR)')
            ->assertSee('Lokasi APAR')
            ->assertSee('Gudang C01')
            ->assertSee('Tanggal Kadaluarsa APAR')
            ->assertSee('17/11/2026 - 17/11/2028')
            ->assertSee('Kondisi Luar Tabung')
            ->assertSee('Pin Segel')
            ->assertSee('Nozzole')
            ->assertSee('Dikocok')
            ->assertSee('Diperiksa Oleh')
            ->assertSee('17/12/2026')
            ->assertSee('Pastikan jarum Manometer di zona hijau')
            ->assertSee('FORM/GA/019/23')
            ->assertSee('master/apar/images/manometer.png', false)
            ->assertSee('master/apar/images/logo.png', false);

        // masa 24 bulan = 25 baris (bulan ke-0 s/d ke-24) x 11 kolom;
        // tanggal terakhir hanya muncul di baris terakhir dan di rentang kadaluarsa.
        $this->assertSame(2, substr_count($response->getContent(), '17/11/2028'));
        $this->assertSame(275, substr_count($response->getContent(), '<td>'));
    }

    public function test_print_page_rows_stop_at_expired_date(): void
    {
        $apar = Apar::create($this->payload([
            'jadwal' => '2026-11-17',
            'masa' => 12,
        ]));

        $response = $this->get(route('apars.print', $apar));

        $response->assertOk()
            ->assertSee('17/11/2026 - 17/11/2027')
            ->assertDontSee('17/12/2027');

        // masa 12 bulan = 13 baris bertanggal; tanggal kadaluarsa muncul 2x
        // (rentang + baris terakhir). Baris tabel tetap 25 mengikuti template
        // (sisanya kosong, tidak dikurangi).
        $this->assertSame(2, substr_count($response->getContent(), '17/11/2027'));
        $this->assertSame(275, substr_count($response->getContent(), '<td>'));
    }

    public function test_print_page_extends_rows_when_masa_over_24_months(): void
    {
        $apar = Apar::create($this->payload([
            'jadwal' => '2026-11-17',
            'masa' => 36,
        ]));

        $response = $this->get(route('apars.print', $apar));

        $response->assertOk()
            ->assertSee('17/11/2026 - 17/11/2029')
            ->assertDontSee('17/12/2029');

        // masa 36 bulan = 37 baris (ditambah manual melewati 25 baris template)
        // x 11 kolom; tanggal kadaluarsa muncul 2x (rentang + baris terakhir).
        $this->assertSame(2, substr_count($response->getContent(), '17/11/2029'));
        $this->assertSame(407, substr_count($response->getContent(), '<td>'));
    }

    public function test_expired_adds_masa_as_months(): void
    {
        $apar = Apar::create($this->payload([
            'jadwal' => '2026-11-17',
            'masa' => 6,
        ]));

        $this->assertSame('2027-05-17', $apar->expired);
    }
}
