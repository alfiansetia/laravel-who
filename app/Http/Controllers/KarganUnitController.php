<?php

namespace App\Http\Controllers;

use App\Models\KarganUnit;
use App\Models\KarganUnitItem;
use App\Models\Product;
use App\Models\Vendor;
use App\Services\Odoo\OdooClient;
use App\Services\StockServices;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use PhpOffice\PhpWord\TemplateProcessor;
use ZipArchive;

class KarganUnitController extends Controller
{
    public function __construct()
    {
        $this->middleware('env_auth')->only(['destroy', 'destroy_batch']);
    }

    public function index(Request $request)
    {
        if ($request->wantsJson()) {
            $perPage = min((int) $request->input('per_page', 25), 200);
            $page = max((int) $request->input('page', 1), 1);

            $query = KarganUnit::query()->with(['vendor:id,name', 'product:id,code,name'])->withCount('items');

            if ($request->filled('product')) {
                $keyword = $request->input('product');
                $query->whereHas('product', function ($q2) use ($keyword) {
                    $q2->where('code', 'like', "%{$keyword}%")
                        ->orWhere('name', 'like', "%{$keyword}%");
                });
            }

            if ($request->filled('sn')) {
                $keyword = $request->input('sn');
                $query->whereHas('items', function ($q2) use ($keyword) {
                    $q2->where('sn', 'like', "%{$keyword}%");
                });
            }

            if ($request->filled('search')) {
                $keyword = $request->search;
                $query->where(function ($q) use ($keyword) {
                    $q->whereHas('product', function ($q2) use ($keyword) {
                        $q2->where('code', 'like', "%{$keyword}%")
                            ->orWhere('name', 'like', "%{$keyword}%");
                    })->orWhereHas('vendor', function ($q2) use ($keyword) {
                        $q2->where('name', 'like', "%{$keyword}%");
                    })->orWhereHas('items', function ($q2) use ($keyword) {
                        $q2->where('sn', 'like', "%{$keyword}%");
                    });
                });
            }

            $total = (clone $query)->count();

            $data = $query->orderBy('id', 'desc')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get();

            return response()->json([
                'data' => $data,
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => (int) ceil($total / $perPage),
            ]);
        }

        return Inertia::render('KarganUnit/Index', [
            'title' => 'Kargan Unit',
            'filters' => $request->only(['search', 'product', 'sn', 'page']),
        ]);
    }

    public function create()
    {
        return Inertia::render('KarganUnit/Create', [
            'title' => 'Buat Kargan Unit',
            'products' => Product::query()->select('id', 'code', 'name', 'odoo_id')->orderBy('code')->limit(50)->get(),
            'vendors' => Vendor::query()->select('id', 'name')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validate($request, $this->rules());
        $this->assertSnsAvailable(null, $data['sns'] ?? []);

        $unit = DB::transaction(function () use ($data) {
            $unit = KarganUnit::create([
                'vendor_id' => $data['vendor_id'] ?? null,
                'product_id' => $data['product_id'],
                'masa' => $data['masa'] ?? 1,
            ]);
            $this->syncItems($unit, $data['sns'] ?? null);

            return $unit;
        });

        if ($request->wantsJson()) {
            return $this->sendResponse($unit->load(['vendor', 'product', 'items']), 'Created!');
        }

        return redirect()->route('kargan_units.edit', $unit)->with('success', 'Kargan unit dibuat. Silakan masukkan SN.');
    }

    public function show(Request $request, $id)
    {
        $unit = KarganUnit::query()->with(['vendor:id,name', 'product:id,code,name', 'items'])->find($id);
        if (! $unit) {
            if ($request->wantsJson()) {
                return $this->sendNotFound();
            }
            abort(404);
        }

        if ($request->wantsJson()) {
            return $this->sendResponse($unit);
        }

        return redirect()->route('kargan_units.index');
    }

    public function edit(KarganUnit $karganUnit)
    {
        $karganUnit->load(['vendor:id,name', 'product:id,code,name,odoo_id', 'items']);
        $products = Product::query()->select('id', 'code', 'name', 'odoo_id')->orderBy('code')->limit(50)->get();
        if ($karganUnit->product_id && ! $products->contains('id', $karganUnit->product_id)) {
            $extra = Product::query()->select('id', 'code', 'name', 'odoo_id')->find($karganUnit->product_id);
            if ($extra) {
                $products->push($extra);
            }
        }

        return Inertia::render('KarganUnit/Edit', [
            'title' => 'Edit Kargan Unit',
            'record' => $karganUnit,
            'products' => $products,
            'vendors' => Vendor::query()->select('id', 'name')->orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, $id)
    {
        $unit = KarganUnit::find($id);
        if (! $unit) {
            if ($request->wantsJson()) {
                return $this->sendNotFound();
            }
            abort(404);
        }
        $data = $this->validate($request, $this->rules());
        $this->assertSnsAvailable((int) $unit->id, $data['sns'] ?? []);

        DB::transaction(function () use ($unit, $data) {
            $unit->update([
                'vendor_id' => $data['vendor_id'] ?? null,
                'product_id' => $data['product_id'],
                'masa' => $data['masa'] ?? 1,
            ]);
            $this->syncItems($unit, $data['sns'] ?? null);
        });

        if ($request->wantsJson()) {
            return $this->sendResponse($unit->load(['vendor', 'product', 'items']), 'Updated!');
        }

        return redirect()->route('kargan_units.index')->with('success', 'Kargan unit disimpan.');
    }

    public function destroy(Request $request, $id)
    {
        $unit = KarganUnit::find($id);
        if (! $unit) {
            if ($request->wantsJson()) {
                return $this->sendNotFound();
            }
            abort(404);
        }
        $unit->delete();

        if ($request->wantsJson()) {
            return $this->sendResponse($unit, 'Deleted!');
        }

        return redirect()->back()->with('success', 'Kargan unit dihapus.');
    }

    public function destroy_batch(Request $request)
    {
        $this->validate($request, [
            'ids' => 'required|array',
            'ids.*' => 'integer|exists:kargan_units,id',
        ]);
        $deleted = KarganUnit::whereIn('id', $request->ids)->delete();

        if ($request->wantsJson()) {
            return $this->sendResponse(['deleted_count' => $deleted], 'Kargan unit dihapus.');
        }

        return redirect()->back()->with('success', 'Kargan unit dihapus.');
    }

    /**
     * Lot/SN stock untuk satu product lokal.
     *
     * `products.odoo_id` menyimpan product.template, sedangkan
     * stock.quant menunjuk product.product (varian) — jadi resolve
     * dulu template → varian, lalu gabung lot semua varian.
     */
    public function stockLots(Request $request, StockServices $stock, OdooClient $odoo)
    {
        $data = $this->validate($request, [
            'odoo_id' => 'required|integer',
            'location' => 'nullable|string|max:200',
        ]);

        $variants = $odoo->searchRead('product.product', [[
            'product_tmpl_id', 'in', [(int) $data['odoo_id']],
        ]], ['id'], 50, 0);
        $ids = collect(Arr::get($variants, 'records', []))->pluck('id')->filter()->values();
        if ($ids->isEmpty()) {
            // Fallback: odoo_id ternyata sudah id varian.
            $ids = collect([(int) $data['odoo_id']]);
        }

        $rows = collect();
        // Default lokasi Center (sama kayak halaman Stock); kosong = semua lokasi.
        $locations = $request->input('location', 'center');
        foreach ($ids as $variantId) {
            foreach ($stock->lot((int) $variantId, $locations, 500) as $row) {
                $rows->push($row);
            }
        }
        $rows = $rows
            ->filter(fn ($row) => trim((string) ($row['lot'] ?? '')) !== '' && (float) ($row['quantity'] ?? 0) > 0)
            ->sortBy([['location', 'asc'], ['lot', 'asc']])
            ->values();

        if ($request->wantsJson()) {
            return $this->sendResponse($rows, 'OK');
        }

        return redirect()->back();
    }

    /**
     * Tambah SN bulk — langsung tersimpan (dipakai modal Stock/DO/RI
     * dan import textarea). SN yang sudah ada dilewati, bukan error.
     */
    public function store_items(Request $request, $id)
    {
        $unit = KarganUnit::find($id);
        if (! $unit) {
            if ($request->wantsJson()) {
                return $this->sendNotFound();
            }
            abort(404);
        }
        $data = $this->validate($request, [
            'sns' => 'required|array|min:1|max:500',
            'sns.*' => 'required|string|max:200|distinct',
        ]);

        $sns = collect($data['sns'])->map(fn ($sn) => trim((string) $sn))->filter()->unique()->values();
        $existing = $unit->items()->pluck('sn')->all();
        $taken = $this->takenSns((int) $unit->id, $sns->all());
        $takenSns = array_keys($taken);
        $fresh = $sns->reject(fn ($sn) => in_array($sn, $existing, true) || in_array($sn, $takenSns, true))->values();
        foreach ($fresh as $sn) {
            $unit->items()->create(['sn' => $sn]);
        }

        $payload = [
            'added' => $fresh->count(),
            'skipped' => $sns->count() - $fresh->count() - count($takenSns),
            'taken' => $taken,
            'items' => $unit->items()->orderBy('id')->get(),
        ];

        if ($request->wantsJson()) {
            return $this->sendResponse($payload, $fresh->count().' SN ditambahkan.');
        }

        return redirect()->back()->with('success', $fresh->count().' SN ditambahkan.');
    }

    /**
     * Hapus SEMUA SN milik 1 unit (tombol Hapus Semua di form edit).
     */
    public function destroy_items(Request $request, $id)
    {
        $unit = KarganUnit::find($id);
        if (! $unit) {
            if ($request->wantsJson()) {
                return $this->sendNotFound();
            }
            abort(404);
        }
        $deleted = $unit->items()->delete();

        if ($request->wantsJson()) {
            return $this->sendResponse(['deleted_count' => $deleted], "{$deleted} SN dihapus.");
        }

        return redirect()->back()->with('success', "{$deleted} SN dihapus.");
    }

    /**
     * Ubah 1 SN — dipakai inline-edit tabel (langsung tersimpan per baris).
     */
    public function update_item(Request $request, $id, $itemId)
    {
        $unit = KarganUnit::find($id);
        $item = $unit ? $unit->items()->whereKey($itemId)->first() : null;
        if (! $item) {
            if ($request->wantsJson()) {
                return $this->sendNotFound();
            }
            abort(404);
        }
        $data = $this->validate($request, [
            'sn' => 'required|string|max:200',
        ]);
        $sn = trim((string) $data['sn']);
        if ($sn === '') {
            throw ValidationException::withMessages(['sn' => ['SN wajib diisi.']]);
        }
        if ($sn === $item->sn) {
            if ($request->wantsJson()) {
                return $this->sendResponse($item, 'Tidak ada perubahan.');
            }

            return redirect()->back()->with('success', 'Tidak ada perubahan.');
        }
        if ($unit->items()->where('sn', $sn)->whereKeyNot($item->id)->exists()) {
            throw ValidationException::withMessages(['sn' => ['SN sudah ada di unit ini.']]);
        }
        $taken = $this->takenSns((int) $unit->id, [$sn]);
        if (! empty($taken)) {
            $owner = $taken[$sn] ?? 'unit lain';
            throw ValidationException::withMessages(['sn' => ["SN sudah dipakai {$owner}."]]);
        }
        $item->update(['sn' => $sn]);

        if ($request->wantsJson()) {
            return $this->sendResponse($item, 'SN disimpan.');
        }

        return redirect()->back()->with('success', 'SN disimpan.');
    }

    /**
     * Hapus 1 SN — langsung terhapus (tidak menunggu Simpan).
     */
    public function destroy_item(Request $request, $id, $itemId)
    {
        $unit = KarganUnit::find($id);
        $item = $unit ? $unit->items()->whereKey($itemId)->first() : null;
        if (! $item) {
            if ($request->wantsJson()) {
                return $this->sendNotFound();
            }
            abort(404);
        }
        $item->delete();

        if ($request->wantsJson()) {
            return $this->sendResponse($item, 'SN dihapus.');
        }

        return redirect()->back()->with('success', 'SN dihapus.');
    }

    /**
     * Unduh 1 unit sebagai 1 file DOCX gabungan (A6 landscape,
     * 1 SN = 1 halaman). Template: public/master/template_kargan_a6.docx.
     * Dukung ?items=id1,id2 (atau array) untuk unduh sebagian / 1 SN saja.
     */
    public function download(Request $request, KarganUnit $karganUnit)
    {
        $karganUnit->loadMissing(['vendor:id,name', 'product:id,code,name', 'items']);
        $items = $karganUnit->items->sortBy('id')->values();
        if ($items->isEmpty()) {
            return redirect()->back()->with('error', 'Unit ini belum punya SN.');
        }

        $filter = $request->input('items', $request->input('item'));
        if ($filter !== null && $filter !== '') {
            $ids = is_array($filter) ? $filter : explode(',', (string) $filter);
            $ids = collect($ids)->map(fn ($v) => (int) $v)->filter(fn ($v) => $v > 0)->unique()->values();
            $items = $items->whereIn('id', $ids->all())->values();
            if ($items->isEmpty()) {
                return redirect()->back()->with('error', 'SN yang dipilih tidak ditemukan.');
            }
        }

        $files = [];
        foreach ($items as $item) {
            $files[] = $this->buildDocxPath($karganUnit, (string) $item->sn);
        }

        $suffix = $items->count() === 1 ? '-'.preg_replace('/[^A-Za-z0-9]+/', '-', (string) $items->first()->sn) : '-'.$items->count().'sn';
        $name = 'kargan-unit-'.$karganUnit->id.$suffix.'-'.now()->format('Ymd-His').'.docx';
        $path = storage_path('app/'.$name);
        $this->mergeDocxBodies($files, $path);

        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        return response()->download($path)->deleteFileAfterSend();
    }

    protected function rules(): array
    {
        return [
            'vendor_id' => 'nullable|integer|exists:vendors,id',
            'product_id' => 'required|integer|exists:products,id',
            'masa' => 'nullable|integer|min:1|max:20',
            'sns' => 'nullable|array|min:1|max:500',
            'sns.*' => 'required|string|max:200|distinct',
        ];
    }

    protected function syncItems(KarganUnit $unit, ?array $sns): void
    {
        if ($sns === null) {
            return;
        }
        $sns = collect($sns)->map(fn ($sn) => trim((string) $sn))->filter()->unique()->values();
        $unit->items()->whereNotIn('sn', $sns->all())->delete();
        $existing = $unit->items()->pluck('sn')->all();
        foreach ($sns as $sn) {
            if (! in_array($sn, $existing, true)) {
                $unit->items()->create(['sn' => $sn]);
            }
        }
    }

    /**
     * SN yang sudah dipakai unit LAIN (sn => label unit pemilik).
     * Dipakai untuk menolak dobel saat create/update, atau melewati
     * saat bulk-add.
     */
    protected function takenSns(?int $exceptUnitId, array $sns): array
    {
        $sns = collect($sns)->map(fn ($sn) => trim((string) $sn))->filter()->unique()->values()->all();
        if (empty($sns)) {
            return [];
        }
        $query = KarganUnitItem::query()->with(['unit:id,product_id', 'unit.product:id,code'])->whereIn('sn', $sns);
        if ($exceptUnitId) {
            $query->where('kargan_unit_id', '!=', $exceptUnitId);
        }
        $taken = [];
        foreach ($query->get() as $item) {
            $code = $item->unit?->product?->code ?? '-';
            $taken[$item->sn] = "unit #{$item->kargan_unit_id} [{$code}]";
        }

        return $taken;
    }

    /**
     * Tolak 422 bila ada SN yang sudah dipakai unit lain.
     */
    protected function assertSnsAvailable(?int $exceptUnitId, ?array $sns): void
    {
        $taken = $this->takenSns($exceptUnitId, (array) $sns);
        if (empty($taken)) {
            return;
        }
        $list = collect($taken)->map(fn ($owner, $sn) => "{$sn} ({$owner})");
        $shown = $list->take(10)->implode(', ');
        $rest = $list->count() - 10;
        $more = $rest > 0 ? " dan {$rest} lainnya" : '';
        throw ValidationException::withMessages([
            'sns' => ["SN sudah dipakai: {$shown}{$more}."],
        ]);
    }

    protected function buildDocxPath(KarganUnit $unit, string $sn): string
    {
        $file = public_path('master/template_kargan_a6.docx');
        $vendor = $unit->vendor->name ?? '-';
        $product = $unit->product ? '['.$unit->product->code.'] '.$unit->product->name : '-';

        $template = new TemplateProcessor($file);
        $template->setValue('vendor', htmlspecialchars($vendor));
        $template->setValue('product', htmlspecialchars($product));
        $template->setValue('sn', htmlspecialchars($sn));
        $template->setValue('masa', htmlspecialchars($unit->masaLabel()));

        $path = storage_path('app/kargan-unit-'.$unit->id.'-'.md5($sn.microtime()).'.docx');
        $template->saveAs($path);

        return $path;
    }

    /**
     * Gabung N docx satu template jadi 1 file: body digabung dengan
     * page break antar dokumen (copy dari KarganController).
     */
    protected function mergeDocxBodies(array $files, string $output): void
    {
        $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        copy($files[0], $output);

        foreach (array_slice($files, 1) as $file) {
            $this->appendDocxBody($output, $file, $wordNs);
        }
    }

    protected function appendDocxBody(string $basePath, string $appendPath, string $wordNs): void
    {
        $zipBase = new ZipArchive;
        $zipBase->open($basePath);
        $base = new \DOMDocument;
        $base->loadXML($zipBase->getFromName('word/document.xml'));
        $xp = new \DOMXPath($base);
        $xp->registerNamespace('w', $wordNs);
        $baseBody = $xp->query('/w:document/w:body')->item(0);
        $baseSect = $xp->query('w:sectPr', $baseBody)->item(0);

        $zipApp = new ZipArchive;
        $zipApp->open($appendPath);
        $app = new \DOMDocument;
        $app->loadXML($zipApp->getFromName('word/document.xml'));
        $zipApp->close();
        $axp = new \DOMXPath($app);
        $axp->registerNamespace('w', $wordNs);
        $appBody = $axp->query('/w:document/w:body')->item(0);

        $br = $base->createElementNS($wordNs, 'w:p');
        $r = $base->createElementNS($wordNs, 'w:r');
        $brEl = $base->createElementNS($wordNs, 'w:br');
        $brEl->setAttributeNS($wordNs, 'type', 'page');
        $r->appendChild($brEl);
        $br->appendChild($r);
        if ($baseSect) {
            $baseBody->insertBefore($br, $baseSect);
        } else {
            $baseBody->appendChild($br);
        }

        foreach (iterator_to_array($appBody->childNodes) as $node) {
            if ($node->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            if ($node->localName === 'sectPr') {
                continue;
            }
            $imported = $base->importNode($node, true);
            if ($baseSect) {
                $baseBody->insertBefore($imported, $baseSect);
            } else {
                $baseBody->appendChild($imported);
            }
        }

        $zipBase->addFromString('word/document.xml', $base->saveXML());
        $zipBase->close();
    }
}
