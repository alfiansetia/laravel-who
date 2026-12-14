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
        $this->assertSnsAvailable(null, $data['sns'] ?? [], (int) $data['product_id']);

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
        // Validasi set SN AKHIR terhadap produk TUJUAN (penting saat ganti
        // produk tanpa kirim ulang sns — SN lama ikut pindah produk).
        $finalSns = $data['sns'] ?? $unit->items()->pluck('sn')->all();
        $this->assertSnsAvailable((int) $unit->id, $finalSns, (int) $data['product_id']);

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

    /**
     * Duplikasi header unit saja (vendor/product/masa) tanpa items,
     * agar SN tetap unik per unit.
     */
    public function duplicate(Request $request, KarganUnit $karganUnit)
    {
        $data = $karganUnit->replicate();
        $data->save();

        if ($request->wantsJson()) {
            return $this->sendResponse($data->load(['vendor', 'product']), 'Kargan unit diduplikasi (tanpa SN).');
        }

        return redirect()->route('kargan_units.edit', $data)->with('success', 'Kargan unit diduplikasi (tanpa SN).');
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
        $taken = $this->takenSns((int) $unit->id, $sns->all(), (int) $unit->product_id);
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
        $taken = $this->takenSns((int) $unit->id, [$sn], (int) $unit->product_id);
        if (! empty($taken)) {
            $owner = $taken[$sn] ?? 'unit lain (produk yang sama)';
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
     *
     * Single-pass: template dibaca SEKALI, tiap SN cuma str_replace
     * di memori lalu digabung dengan page-break. Tanpa file temp per SN
     * dan tanpa merge DOM berulang (yang bikin 500 SN lambat).
     */
    public function download(Request $request, KarganUnit $karganUnit)
    {
        $karganUnit->loadMissing(['vendor:id,name', 'product:id,code,name', 'items']);
        $items = $karganUnit->items->sortBy('id')->values();
        if ($items->isEmpty()) {
            if ($this->isApi($request)) {
                return $this->sendError('Unit ini belum punya SN.', 404);
            }

            return redirect()->back()->with('error', 'Unit ini belum punya SN.');
        }

        $filter = $request->input('items', $request->input('item'));
        if ($filter !== null && $filter !== '') {
            $ids = is_array($filter) ? $filter : explode(',', (string) $filter);
            $ids = collect($ids)->map(fn ($v) => (int) $v)->filter(fn ($v) => $v > 0)->unique()->values();
            $items = $items->whereIn('id', $ids->all())->values();
            if ($items->isEmpty()) {
                if ($this->isApi($request)) {
                    return $this->sendError('SN yang dipilih tidak ditemukan.', 404);
                }

                return redirect()->back()->with('error', 'SN yang dipilih tidak ditemukan.');
            }
        }

        $vendor = $karganUnit->vendor->name ?? '-';
        $product = $karganUnit->product ? '['.$karganUnit->product->code.'] '.$karganUnit->product->name : '-';

        $rawCode = $karganUnit->product->code ?? ('kargan-unit-'.$karganUnit->id);
        $safeCode = trim(preg_replace('/[^A-Za-z0-9.\-]+/', '-', (string) $rawCode), '-');
        if ($safeCode === '') {
            $safeCode = 'kargan-unit-'.$karganUnit->id;
        }
        $date = $karganUnit->created_at ? $karganUnit->created_at->format('d_m_Y') : now()->format('d_m_Y');
        $downloadName = $safeCode.'_'.$date.'.docx';

        $path = $this->buildMergedDocx(
            $karganUnit->id,
            $vendor,
            $product,
            $items->map(fn ($item) => (string) $item->sn)->all(),
            $karganUnit->masaLabel()
        );

        return response()->download($path, $downloadName)->deleteFileAfterSend();
    }

    /**
     * Cetak kartu garansi sebagai HTML siap print (A6 landscape,
     * 1 SN = 1 halaman). Dukung ?items=id1,id2 untuk cetak sebagian.
     */
    public function print(Request $request, KarganUnit $karganUnit)
    {
        $karganUnit->loadMissing(['vendor:id,name', 'product:id,code,name', 'items']);
        $items = $karganUnit->items->sortBy('id')->values();
        if ($items->isEmpty()) {
            if ($this->isApi($request)) {
                return $this->sendError('Unit ini belum punya SN.', 404);
            }

            return redirect()->back()->with('error', 'Unit ini belum punya SN.');
        }

        $filter = $request->input('items', $request->input('item'));
        if ($filter !== null && $filter !== '') {
            $ids = is_array($filter) ? $filter : explode(',', (string) $filter);
            $ids = collect($ids)->map(fn ($v) => (int) $v)->filter(fn ($v) => $v > 0)->unique()->values();
            $items = $items->whereIn('id', $ids->all())->values();
            if ($items->isEmpty()) {
                if ($this->isApi($request)) {
                    return $this->sendError('SN yang dipilih tidak ditemukan.', 404);
                }

                return redirect()->back()->with('error', 'SN yang dipilih tidak ditemukan.');
            }
        }

        return response()->view('kargan_unit.print', [
            'unitId' => $karganUnit->id,
            'vendor' => $karganUnit->vendor->name ?? '-',
            'productLabel' => $karganUnit->product ? '['.$karganUnit->product->code.'] '.$karganUnit->product->name : '-',
            'masa' => $karganUnit->masaLabel(),
            'items' => $items->map(fn ($item) => (string) $item->sn)->values(),
        ]);
    }

    /**
     * Bangun 1 DOCX berisi N halaman dari template: 1 SN = 1 halaman.
     * vendor/product/masa sama untuk semua halaman, hanya SN yang beda —
     * jadi di-escape sekali di depan, lalu per SN tinggal str_replace.
     */
    protected function buildMergedDocx(int $unitId, string $vendor, string $product, array $sns, string $masa): string
    {
        $zip = new ZipArchive;
        $zip->open(public_path('master/template_kargan_a6.docx'));
        $xml = $zip->getFromName('word/document.xml');
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === 'word/document.xml' || str_ends_with($name, '/')) {
                continue;
            }
            $content = $zip->getFromIndex($i);
            if (is_string($content)) {
                $entries[$name] = $content;
            }
        }
        $zip->close();

        $bodyOpen = '<w:body>';
        $at = strpos($xml, $bodyOpen) + strlen($bodyOpen);
        $head = substr($xml, 0, $at);
        $rest = substr($xml, $at);
        $sectAt = strrpos($rest, '<w:sectPr');
        $bodyInner = substr($rest, 0, $sectAt);
        $tail = substr($rest, $sectAt);

        $vendor = htmlspecialchars($vendor);
        $product = htmlspecialchars($product);
        $masa = htmlspecialchars($masa);
        $break = '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';

        $pages = [];
        foreach ($sns as $sn) {
            $pages[] = str_replace(
                ['${vendor}', '${product}', '${sn}', '${masa}'],
                [$vendor, $product, htmlspecialchars($sn), $masa],
                $bodyInner
            );
        }

        $name = 'kargan-unit-'.$unitId.'-'.uniqid().'.docx';
        $path = storage_path('app/'.$name);
        $out = new ZipArchive;
        $out->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $entryName => $content) {
            $out->addFromString($entryName, $content);
        }
        $out->addFromString('word/document.xml', $head.implode($break, $pages).$tail);
        $out->close();

        return $path;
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
     * SN yang sudah dipakai unit LAIN dengan PRODUK YANG SAMA
     * (sn => label unit pemilik). SN kembar di produk BERBEDA diizinkan.
     * Dipakai untuk menolak dobel saat create/update, atau melewati
     * saat bulk-add.
     */
    protected function takenSns(?int $exceptUnitId, array $sns, ?int $productId = null): array
    {
        $sns = collect($sns)->map(fn ($sn) => trim((string) $sn))->filter()->unique()->values()->all();
        if (empty($sns)) {
            return [];
        }
        $query = KarganUnitItem::query()->with(['unit:id,product_id', 'unit.product:id,code'])->whereIn('sn', $sns);
        if ($productId) {
            $query->whereHas('unit', fn ($q) => $q->where('product_id', $productId));
        }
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
     * Tolak 422 bila ada SN yang sudah dipakai unit lain
     * dengan produk yang sama.
     */
    protected function assertSnsAvailable(?int $exceptUnitId, ?array $sns, ?int $productId = null): void
    {
        $taken = $this->takenSns($exceptUnitId, (array) $sns, $productId);
        if (empty($taken)) {
            return;
        }
        $list = collect($taken)->map(fn ($owner, $sn) => "{$sn} ({$owner})");
        $shown = $list->take(10)->implode(', ');
        $rest = $list->count() - 10;
        $more = $rest > 0 ? " dan {$rest} lainnya" : '';
        throw ValidationException::withMessages([
            'sns' => ["SN sudah dipakai di produk yang sama: {$shown}{$more}."],
        ]);
    }
}
