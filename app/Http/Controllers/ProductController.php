<?php

namespace App\Http\Controllers;

use App\Models\IzinEdar;
use App\Models\Product;
use App\Services\ExcelService;
use App\Services\ProductMoveService;
use App\Services\ProductServices;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use ZipArchive;

class ProductController extends Controller
{
    protected $excelService;

    public function __construct(ExcelService $excelService)
    {
        $this->excelService = $excelService;
        // Sync massal dari Odoo wajib login; baca (index/show/search/dll) tetap publik.
        $this->middleware('env_auth')->only(['sync', 'apply', 'aklApply', 'aklCheckIzinEdar']);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        if ($request->wantsJson()) {
            // Mode ringan untuk dropdown/filter: hanya id, code, name sekaligus.
            if ($request->boolean('compact')) {
                $data = Product::query()
                    ->orderBy('code', 'ASC')
                    ->get(['id', 'code', 'name']);

                return $this->sendResponse($data, 'Success!');
            }

            $data = Product::query()
                ->withCount(['images', 'packs'])
                ->with(['pltbb:id,product_id,p,l,t,b', 'sop:id,product_id'])
                ->orderBy('code', 'ASC')
                ->get(['id', 'code', 'name', 'akl', 'akl_exp', 'desc'])
                ->map(function ($p) {
                    $p->pltbb_complete = $p->pltbb && $p->pltbb->is_complete;
                    $p->has_pltbb = ! is_null($p->pltbb);
                    $p->has_sop = ! is_null($p->sop);
                    $p->has_image = $p->images_count > 0;
                    $p->has_pl = $p->packs_count > 0;
                    $p->pltbb_display = $p->pltbb
                        ? "{$p->pltbb->p}x{$p->pltbb->l}x{$p->pltbb->t}/{$p->pltbb->b}"
                        : '-';
                    unset($p->pltbb, $p->sop);

                    return $p;
                });

            return $this->sendResponse($data, 'Success!');
        }

        return Inertia::render('Product/Index', [
            'title' => 'Data Product',
            'filters' => $request->only(['search']),
        ]);
    }

    public function show(Request $request, $id)
    {
        $data = Product::query()->with(['packs.vendor', 'packs.items', 'sop.items', 'images', 'pltbb'])->find($id);
        if (! $data) {
            if ($request->wantsJson()) {
                return $this->sendNotFound();
            }

            return redirect()->back()->with('error', 'Data Tidak Ditemukan');
        }

        return $this->sendResponse($data, 'Success!');
    }

    public function move(Request $request, $id, ProductMoveService $moves)
    {
        $product = Product::query()->with(['packs.items', 'sop.items'])->find($id);
        if (! $product) {
            if ($request->wantsJson()) {
                return $this->sendNotFound();
            }

            return redirect()->back()->with('error', 'Data Tidak Ditemukan');
        }
        if (! $product->odoo_id) {
            if ($request->wantsJson()) {
                return $this->sendNotFound();
            }

            return redirect()->back()->with('error', 'Data Tidak Ditemukan');
        }
        $data = $moves->getAll($product->odoo_id);

        if ($request->wantsJson()) {
            return $this->sendResponse($data['records'] ?? [], 'Success!');
        }

        return redirect()->back()->with('success', 'Success!');
    }

    /**
     * Tahap 1 — Preview (human in the loop): ambil dari Odoo, bandingkan
     * dengan DB, JANGAN simpan. Kembalikan hanya diff (baru + berubah)
     * agar payload kecil + user bisa checklist mana yang di-apply.
     */
    public function sync(Request $request, ProductServices $products)
    {
        $records = $products->getAll();
        $odoo = $this->mapOdooProducts($records);

        $existing = Product::query()
            ->get(['code', 'odoo_id', 'name', 'akl', 'akl_exp', 'desc'])
            ->keyBy('code');

        $changes = [];
        $unchanged = 0;
        foreach ($odoo as $code => $new) {
            $old = $existing->get($code);
            if (! $old) {
                $changes[] = [
                    'code' => $code,
                    'status' => 'new',
                    'changed_fields' => ['odoo_id', 'name', 'akl', 'akl_exp', 'desc'],
                    'old' => null,
                    'new' => $new,
                ];

                continue;
            }
            $oldArr = [
                'odoo_id' => $old->odoo_id,
                'name' => $old->name,
                'akl' => $old->akl,
                'akl_exp' => $old->akl_exp,
                'desc' => $old->desc,
            ];
            $changedFields = $this->diffFields($oldArr, $new);
            if (empty($changedFields)) {
                $unchanged++;

                continue;
            }
            $changes[] = [
                'code' => $code,
                'status' => 'changed',
                'changed_fields' => array_values(array_diff($changedFields, ['code'])),
                'old' => array_merge(['code' => $code], $oldArr),
                'new' => $new,
            ];
        }

        $odooCodes = array_keys($odoo);
        $missing = $existing->keys()->diff($odooCodes)->map(function ($code) use ($existing) {
            $p = $existing->get($code);

            return [
                'code' => $code,
                'odoo_id' => $p->odoo_id,
                'name' => $p->name,
                'akl' => $p->akl,
                'akl_exp' => $p->akl_exp,
            ];
        })->values()->all();

        $payload = [
            'summary' => [
                'total_odoo' => count($odoo),
                'new' => collect($changes)->where('status', 'new')->count(),
                'changed' => collect($changes)->where('status', 'changed')->count(),
                'unchanged' => $unchanged,
                'missing_in_odoo' => count($missing),
            ],
            'changes' => $changes,
            'missing' => $missing,
        ];

        if ($request->wantsJson()) {
            return $this->sendResponse($payload, 'Success!');
        }

        return redirect()->back()->with('success', 'Success!');
    }

    /**
     * Tahap 2 — Apply: hanya simpan code yang dicentang user di modal.
     * Sumber kebenaran tetap Odoo (fetch ulang), frontend hanya kirim codes.
     */
    public function apply(Request $request, ProductServices $products)
    {
        $validated = $request->validate([
            'codes' => ['required', 'array', 'min:1', 'max:7000'],
            'codes.*' => ['required', 'string', 'max:255'],
        ]);
        $codes = array_values(array_unique($validated['codes']));

        $records = $products->getAll();
        $odoo = $this->mapOdooProducts($records);

        $applied = [];
        foreach (array_chunk($codes, 100) as $chunk) {
            foreach ($chunk as $code) {
                $item = $odoo[$code] ?? null;
                if (! $item) {
                    continue;
                }
                Product::query()->updateOrCreate(
                    ['code' => $code],
                    [
                        'odoo_id' => $item['odoo_id'],
                        'code' => $code,
                        'name' => $item['name'],
                        'akl' => $item['akl'],
                        'akl_exp' => $item['akl_exp'],
                        'desc' => $item['desc'],
                    ]
                );
                $applied[] = $code;
            }
        }

        $skipped = array_values(array_diff($codes, $applied));

        if ($request->wantsJson()) {
            return $this->sendResponse([
                'applied' => $applied,
                'applied_count' => count($applied),
                'skipped' => $skipped,
                'skipped_count' => count($skipped),
            ], 'Success!');
        }

        return redirect()->back()->with('success', 'Success!');
    }

    /**
     * Simpan hasil cocokan AKL lokal (client-side preview).
     * Hanya update kolom akl + akl_exp berdasarkan code. Desc dari file diabaikan.
     */
    public function aklApply(Request $request)
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:5000'],
            'items.*.code' => ['required', 'string', 'max:255'],
            'items.*.akl' => ['nullable', 'string', 'max:255'],
            'items.*.akl_exp' => ['nullable', 'string', 'max:50'],
        ]);

        $file = [];
        foreach ($validated['items'] as $row) {
            $code = trim((string) ($row['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $akl = trim((string) ($row['akl'] ?? ''));
            $file[$code] = [
                'akl' => $akl === '' ? null : $akl,
                'akl_exp' => $this->normalizeAklDate($row['akl_exp'] ?? null),
            ];
        }

        if (empty($file)) {
            return $this->sendError('Tidak ada data valid untuk diterapkan.', 422);
        }

        $existing = Product::query()->whereIn('code', array_keys($file))->get(['id', 'code', 'akl', 'akl_exp'])->keyBy('code');

        $applied = [];
        foreach (array_chunk(array_keys($file), 100) as $chunk) {
            foreach ($chunk as $code) {
                $product = $existing->get($code);
                if (! $product) {
                    continue;
                }
                $product->update([
                    'akl' => $file[$code]['akl'],
                    'akl_exp' => $file[$code]['akl_exp'],
                ]);
                $applied[] = $code;
            }
        }

        $skipped = array_values(array_diff(array_keys($file), $applied));

        if ($request->wantsJson()) {
            return $this->sendResponse([
                'applied' => $applied,
                'applied_count' => count($applied),
                'skipped' => $skipped,
                'skipped_count' => count($skipped),
            ], 'Success!');
        }

        return redirect()->back()->with('success', 'Success!');
    }

    /**
     * Cek akl_exp terbaru dari tabel izin_edars (cocok nomor_izin_edar = akl).
     * Body: { items: [{code, akl?, akl_exp?}] } — akl dari file, fallback ke DB.
     * Return per code: izin_exp_max (MAX tgl_exp) + should_update (hanya bila lebih baru).
     * Yang lebih lama dibiarkan (tidak disarankan downgrade).
     */
    public function aklCheckIzinEdar(Request $request)
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:5000'],
            'items.*.code' => ['required', 'string', 'max:255'],
            'items.*.akl' => ['nullable', 'string', 'max:255'],
            'items.*.akl_exp' => ['nullable', 'string', 'max:50'],
        ]);

        $fileAkl = [];
        $fileExp = [];
        foreach ($validated['items'] as $row) {
            $code = trim((string) ($row['code'] ?? ''));
            if ($code === '' || isset($fileAkl[$code])) {
                continue;
            }
            $akl = trim((string) ($row['akl'] ?? ''));
            $fileAkl[$code] = $akl === '' ? null : $akl;
            $fileExp[$code] = $this->normalizeAklDate($row['akl_exp'] ?? null);
        }
        $codes = array_keys($fileAkl);

        if (empty($codes)) {
            return $this->sendError('Tidak ada data valid untuk dicek.', 422);
        }

        $products = Product::query()->whereIn('code', $codes)->get(['code', 'akl'])->keyBy('code');

        $aklUsed = [];
        foreach ($codes as $code) {
            $a = $fileAkl[$code] ?? trim((string) ($products->get($code)?->akl ?? ''));
            $aklUsed[$code] = $a === '' ? null : $a;
        }

        $distinct = array_values(array_unique(array_filter(array_values($aklUsed))));
        $maxExp = [];
        if (! empty($distinct)) {
            $rows = IzinEdar::query()
                ->whereIn('nomor_izin_edar', $distinct)
                ->selectRaw('nomor_izin_edar, MAX(tgl_exp) as max_exp')
                ->groupBy('nomor_izin_edar')
                ->get();
            foreach ($rows as $r) {
                $maxExp[trim((string) $r->nomor_izin_edar)] = $r->max_exp
                    ? date('Y-m-d', strtotime($r->max_exp))
                    : null;
            }
        }

        $results = [];
        $newer = 0;
        foreach ($codes as $code) {
            $akl = $aklUsed[$code];
            $izinMax = ($akl !== null && isset($maxExp[$akl])) ? $maxExp[$akl] : null;
            $current = $fileExp[$code];
            $should = $izinMax !== null && ($current === null || $izinMax > $current);
            if ($should) {
                $newer++;
            }
            $results[] = [
                'code' => $code,
                'akl_used' => $akl,
                'file_exp' => $current,
                'izin_exp_max' => $izinMax,
                'should_update' => $should,
            ];
        }

        if ($request->wantsJson()) {
            return $this->sendResponse([
                'results' => $results,
                'checked_count' => count($results),
                'newer_count' => $newer,
            ], 'Success!');
        }

        return redirect()->back()->with('success', 'Success!');
    }

    /** Normalisasi tanggal AKL ke Y-m-d atau null (terima Y-m-d, d/m/Y, d-m-Y, strtotime). */
    private function normalizeAklDate(mixed $v): ?string
    {
        if ($v === false || is_null($v)) {
            return null;
        }
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m)) {
            return "{$m[1]}-{$m[2]}-{$m[3]}";
        }
        if (preg_match('/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})/', $s, $m)) {
            $d = str_pad($m[1], 2, '0', STR_PAD_LEFT);
            $mo = str_pad($m[2], 2, '0', STR_PAD_LEFT);
            if (checkdate((int) $mo, (int) $d, (int) $m[3])) {
                return "{$m[3]}-{$mo}-{$d}";
            }

            return null;
        }
        $ts = strtotime($s);
        if ($ts === false) {
            return null;
        }

        return date('Y-m-d', $ts);
    }

    /**
     * Normalisasi satu record Odoo product.template ke bentuk DB.
     * Return null bila tanpa default_code (tidak bisa jadi key).
     *
     * @return array{code:string,odoo_id:int,name:?string,akl:?string,akl_exp:?string,desc:?string}|null
     */
    private function mapOdooProducts(array $records): array
    {
        $out = [];
        foreach ($records as $item) {
            $code = trim((string) ($item['default_code'] ?? ''));
            if ($code === '' || $code === '0') {
                continue;
            }
            $out[$code] = [
                'code' => $code,
                'odoo_id' => isset($item['id']) ? (int) $item['id'] : null,
                'name' => $item['name'] ?? null,
                'akl' => ($item['akl_id'] ?? false) != false ? $item['akl_id'][1] : null,
                'akl_exp' => ($item['x_studio_valid_to_akl'] ?? false) != false
                    ? date('Y-m-d', strtotime($item['x_studio_valid_to_akl'])) : null,
                'desc' => ($item['description'] ?? false) != false ? $item['description'] : null,
            ];
        }

        return $out;
    }

    /** @return string[] daftar field yang berbeda (old vs new). */
    private function diffFields(array $old, array $new): array
    {
        $fields = ['odoo_id', 'name', 'akl', 'akl_exp', 'desc'];
        $diff = [];
        foreach ($fields as $f) {
            if ($this->norm($old[$f] ?? null) !== $this->norm($new[$f] ?? null)) {
                $diff[] = $f;
            }
        }

        return $diff;
    }

    private function norm(mixed $v): ?string
    {
        if ($v === false) {
            return null;
        }
        if (is_null($v)) {
            return null;
        }
        if (is_string($v)) {
            $v = trim($v);

            return $v === '' ? null : $v;
        }

        return (string) $v;
    }

    public function downloadZip($id)
    {
        $product = Product::with(['packs.vendor', 'sop.items'])->find($id);
        if (! $product) {
            return $this->sendNotFound();
        }

        // Clean temp directory
        $tempDir = storage_path('app/temp/'.$product->id.'_'.time());
        if (! File::exists($tempDir)) {
            File::makeDirectory($tempDir, 0777, true);
        }

        $files = [];

        // 1. Generate Combined Pack (PL) file (Multiple sheets inside service)
        $plName = preg_replace('/[^A-Za-z0-9_.\-+()]/', '-', $product->code).'-PL.xlsx';
        $plPath = $this->excelService->generateCombinedPack($product, $product->id.'_'.time().'/'.$plName);
        if ($plPath) {
            $files[$plName] = $plPath;
        }

        // 2. Generate SOP file (Handle multiple sheets inside service)
        $sopName = preg_replace('/[^A-Za-z0-9_.\-+()]/', '-', $product->code).'-SOP.xlsx';
        $sopPath = $this->excelService->generateSop($product, $product->id.'_'.time().'/'.$sopName);
        if ($sopPath) {
            $files[$sopName] = $sopPath;
        }

        if (empty($files)) {
            return $this->sendError('No files to download');
        }

        // 3. Create ZIP
        $zipName = preg_replace('/[^A-Za-z0-9_.\-+() ]/', '-', "{$product->code}").'.zip';
        $zipPath = storage_path("app/temp/{$zipName}");

        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            foreach ($files as $nameInZip => $fullPath) {
                $zip->addFile($fullPath, $nameInZip);
            }
            $zip->close();
        }

        // Cleanup: remove generated excel files immediately after zipping
        File::deleteDirectory($tempDir);

        return response()->download($zipPath)->deleteFileAfterSend(true);
    }

    public function compare(Request $request, $product)
    {
        $product = Product::with(['packs.vendor', 'sop.items', 'pltbb'])
            ->where('code', $product)
            ->first();
        if (! $product) {
            if ($request->wantsJson()) {
                return $this->sendNotFound();
            }

            return redirect()->back()->with('error', 'Data Tidak Ditemukan');
        }

        if ($request->wantsJson()) {
            return $this->sendResponse($product, 'Success!');
        }

        return redirect()->back()->with('success', 'Success!');
    }

    /**
     * Pencarian ringan untuk autocomplete (ref product CODE di form AKL Item).
     * GET /api/products/search?q=xxx  (dicari by code saja)
     */
    public function search(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        if (strlen($q) < 1) {
            if ($request->wantsJson()) {
                return $this->sendResponse([], 'Success!');
            }

            return redirect()->back()->with('success', 'Success!');
        }

        $data = Product::query()
            ->where('code', 'like', "%{$q}%")
            ->orWhere('name', 'like', "%{$q}%")
            ->orderBy('code')
            ->limit(20)
            ->get(['id', 'code', 'name', 'odoo_id']);

        if ($request->wantsJson()) {
            return $this->sendResponse($data, 'Success!');
        }

        return redirect()->back()->with('success', 'Success!');
    }
}
