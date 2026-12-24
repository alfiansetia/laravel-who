<?php

namespace App\Http\Controllers;

use App\Models\AlamatBaru;
use App\Models\Bast;
use App\Models\Koli;
use App\Models\KoliItem;
use App\Models\Product;
use App\Services\DoServices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AlamatBaruController extends Controller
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

            $query = AlamatBaru::query();

            if ($request->filled('search')) {
                $keyword = $request->search;
                $query->where(function ($q) use ($keyword) {
                    $q->where('do', 'like', "%{$keyword}%")
                        ->orWhere('tujuan', 'like', "%{$keyword}%")
                        ->orWhere('ekspedisi', 'like', "%{$keyword}%")
                        ->orWhere('alamat', 'like', "%{$keyword}%")
                        ->orWhere('up', 'like', "%{$keyword}%");
                });
            }

            if ($request->filled('product_id')) {
                $productId = (int) $request->input('product_id');
                $query->whereHas('kolis.items', fn ($q) => $q->where('product_id', $productId));
            }

            $total = (clone $query)->count();

            $data = $query->orderBy('id', 'desc')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get([
                    'id',
                    'do',
                    'tujuan',
                    'alamat',
                    'ekspedisi',
                    'total_koli',
                    'up',
                    'created_at',
                ]);

            return response()->json([
                'data' => $data,
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => (int) ceil($total / $perPage),
            ]);
        }

        return Inertia::render('AlamatBaru/Index', [
            'title' => 'List Alamat Baru',
            'filters' => $request->only(['search', 'page', 'product_id']),
            'products' => Product::query()->select('id', 'code', 'name')->orderBy('code')->get(),
        ]);
    }

    /**
     * Pasangan UP + telepon unik untuk picker form Alamat Baru.
     * GET /alamat-baru/up-options?q=&limit=
     *
     * Unik per pasangan: UP yang sama dengan telepon berbeda tetap baris terpisah.
     * Kata kunci cocok di `up` atau `tlp`.
     */
    public function upOptions(Request $request): JsonResponse
    {
        $keyword = trim((string) $request->input('q', ''));
        $limit = min(max((int) $request->input('limit', 50), 1), 100);

        $query = AlamatBaru::query()
            ->select(['up', 'tlp'])
            ->whereNotNull('up')
            ->where('up', '!=', '')
            ->distinct()
            ->orderBy('up')
            ->orderBy('tlp');

        if ($keyword !== '') {
            $query->where(function ($query) use ($keyword) {
                $query->where('up', 'like', "%{$keyword}%")
                    ->orWhere('tlp', 'like', "%{$keyword}%");
            });
        }

        return $this->sendResponse($query->limit($limit)->get());
    }

    public function create()
    {
        return Inertia::render('AlamatBaru/Create', [
            'title' => 'Create Alamat Baru',
        ]);
    }

    public function edit(AlamatBaru $alamatBaru)
    {
        $data = $alamatBaru;
        $products = Product::query()
            ->select('id', 'code', 'name')
            ->orderBy('code')
            ->get();

        return Inertia::render('AlamatBaru/Edit', [
            'title' => 'Edit Alamat Baru',
            'record' => $data,
            'products' => $products,
        ]);
    }

    public function show(Request $request, AlamatBaru $alamatBaru)
    {
        if ($request->wantsJson()) {
            $data = $alamatBaru->load('kolis.items.product');

            return $this->sendResponse($data);
        }

        $is_split = $request->boolean('split') ?? false;
        $data = $alamatBaru;
        $kolis = $alamatBaru->kolis()
            ->when($request->koli_id, function ($q) use ($request) {
                $q->where('id', $request->koli_id);
            })
            ->with('items.product')
            ->get();

        return view('alamat_baru.show', compact('data', 'kolis', 'is_split'))->with(['title' => 'Detail Alamat Baru']);
    }

    public function store(Request $request)
    {
        $this->validate($request, [
            'tujuan' => 'required',
            'alamat' => 'required',
            'do' => 'required',
        ]);
        $totalKoli = $request->total_koli ?? 0;

        $param = [
            'tujuan' => $request->tujuan,
            'alamat' => $request->alamat,
            'ekspedisi' => $request->ekspedisi,
            'total_koli' => $totalKoli,
            'up' => $request->up,
            'tlp' => $request->tlp,
            'do' => $request->do,
            'epur' => $request->epur,
            'untuk' => $request->untuk,
            'note' => $request->note,
            'note_wh' => $request->note_wh,
        ];
        $alamatBaru = AlamatBaru::create($param);
        if ($totalKoli > 0) {
            $urutan = $totalKoli == 1 ? '1' : "1-$totalKoli";
            Koli::create([
                'alamat_baru_id' => $alamatBaru->id,
                'urutan' => $urutan,
                'order' => $totalKoli,
                'is_asuransi' => 'yes',
            ]);
        }

        if ($request->wantsJson()) {
            return $this->sendResponse($alamatBaru->load('kolis'), 'Created!');
        }

        return redirect()->route('alamat_baru.index')->with('success', 'Created!');
    }

    public function update(Request $request, AlamatBaru $alamatBaru)
    {
        $this->validate($request, [
            'tujuan' => 'required',
            'alamat' => 'required',
            'do' => 'required',
        ]);

        $param = [
            'tujuan' => $request->tujuan,
            'alamat' => $request->alamat,
            'ekspedisi' => $request->ekspedisi,
            'total_koli' => $request->total_koli ?? 0,
            'up' => $request->up,
            'tlp' => $request->tlp,
            'do' => $request->do,
            'epur' => $request->epur,
            'untuk' => $request->untuk,
            'note' => $request->note,
            'note_wh' => $request->note_wh,
        ];
        $alamatBaru->update($param);

        if ($request->wantsJson()) {
            return $this->sendResponse($alamatBaru->load('kolis'), 'Updated!');
        }

        return redirect()->route('alamat_baru.index')->with('success', 'Updated!');
    }

    public function destroy(Request $request, AlamatBaru $alamatBaru)
    {
        $alamatBaru->delete();

        if ($request->wantsJson()) {
            return $this->sendResponse($alamatBaru, 'Deleted!');
        }

        return redirect()->route('alamat_baru.index')->with('success', 'Deleted!');
    }

    public function duplicate(Request $request, AlamatBaru $alamatBaru)
    {
        $data = $alamatBaru->replicate();
        $data->save();

        foreach ($alamatBaru->kolis as $koli) {
            $newKoli = $koli->replicate();
            $newKoli->alamat_baru_id = $data->id;
            $newKoli->save();

            foreach ($koli->items as $item) {
                $newItem = $item->replicate();
                $newItem->koli_id = $newKoli->id;
                $newItem->save();
            }
        }

        if ($request->wantsJson()) {
            return $this->sendResponse($data, 'Success Duplicate!');
        }

        return redirect()->route('alamat_baru.index')->with('success', 'Success Duplicate!');
    }

    public function destroy_batch(Request $request)
    {
        $this->validate($request, [
            'ids' => 'required|array',
            'ids.*' => 'integer|exists:alamat_barus,id',
        ]);
        $deleted = AlamatBaru::whereIn('id', $request->ids)->delete();

        if ($request->wantsJson()) {
            return $this->sendResponse([
                'deleted_count' => $deleted,
            ], 'Alamat Baru deleted successfully.');
        }

        return redirect()->route('alamat_baru.index')->with('success', 'Alamat Baru deleted successfully.');
    }

    public function bast(Request $request, AlamatBaru $alamatBaru, DoServices $doServices)
    {
        $doNumbers = AlamatBaru::parseDoNumbers($alamatBaru->do);
        $no_do = $doNumbers[0] ?? trim((string) $alamatBaru->do);
        $bast = Bast::query()
            ->where('do', $no_do)
            ->first();
        if ($bast) {
            if ($request->wantsJson()) {
                return $this->sendError('BAST Sudah ada!');
            }

            return redirect()->back()->with('error', 'BAST Sudah ada!');
        }
        $response = $doServices->getAll($no_do, 1);
        $do = Arr::get($response, 'records.0', null);
        if (! $do) {
            if ($request->wantsJson()) {
                return $this->sendError('DO tidak ditemukan!');
            }

            return redirect()->back()->with('error', 'DO tidak ditemukan!');
        }
        $bast = Bast::createWithNextNo([
            'do' => $no_do,
            'address' => Str::replace("\n", ' ', $alamatBaru->alamat),
            'name' => $alamatBaru->tujuan,
            'city' => Arr::get($do, 'partner_address3', ''),
        ]);

        if ($request->wantsJson()) {
            return $this->sendResponse($bast, 'Success Create BAST!');
        }

        return redirect()->back()->with('success', 'Success Create BAST!');
    }

    public function koliIndex(Request $request)
    {
        $data = Koli::query()
            ->with(['items.product'])
            ->filter($request->only(['alamat_baru_id']))
            ->get();

        return $this->sendResponse($data);
    }

    public function koliStore(Request $request)
    {
        $this->validate($request, [
            'alamat_baru_id' => 'required|exists:alamat_barus,id',
            'urutan' => [
                'required',
                'string',
                function ($attribute, $value, $fail) {
                    // Format: angka (1), range (1-7), koma (1,3,5), atau campuran
                    // (1-3, 5). Pemisah koma / spasi / titik-koma didukung.
                    $tokens = preg_split('/[,\s;]+/', trim((string) preg_replace('/\s*-\s*/', '-', (string) $value))) ?: [];
                    $tokens = array_values(array_filter(array_map('trim', $tokens), fn ($t) => $t !== ''));
                    if ($tokens === []) {
                        $fail('Format urutan salah. Gunakan format angka (1), range (1-7), atau koma (1,3,5).');

                        return;
                    }
                    foreach ($tokens as $token) {
                        if (preg_match('/^(\d+)\s*-\s*(\d+)$/', $token, $m)) {
                            if ((int) $m[1] <= 0 || (int) $m[1] >= (int) $m[2]) {
                                $fail('Untuk range, angka pertama harus lebih kecil dari angka kedua.');

                                return;
                            }
                        } elseif (! preg_match('/^\d+$/', $token) || (int) $token <= 0) {
                            $fail('Format urutan salah. Gunakan format angka (1), range (1-7), atau koma (1,3,5).');

                            return;
                        }
                    }
                },
            ],
            'nilai' => 'nullable|string',
            'is_do' => 'nullable|in:yes,no',
            'is_pk' => 'nullable|in:yes,no',
            'is_asuransi' => 'nullable|in:yes,no',
            'is_banting' => 'nullable|in:yes,no',
        ]);

        $lastOrder = Koli::where('alamat_baru_id', $request->alamat_baru_id)->max('order') ?? -1;

        $param = [
            'alamat_baru_id' => $request->alamat_baru_id,
            'urutan' => $request->urutan,
            'nilai' => $request->nilai,
            'is_do' => $request->is_do ?? 'no',
            'is_pk' => $request->is_pk ?? 'no',
            'is_asuransi' => $request->is_asuransi ?? 'no',
            'is_banting' => $request->is_banting ?? 'no',
            'order' => $lastOrder + 1,
        ];

        $koli = Koli::create($param);

        if ($request->wantsJson()) {
            return $this->sendResponse($koli->load('items'), 'Koli created!');
        }

        return redirect()->back()->with('success', 'Koli created!');
    }

    public function koliUpdate(Request $request, Koli $koli)
    {
        $this->validate($request, [
            'urutan' => [
                'required',
                'string',
                function ($attribute, $value, $fail) {
                    // Format: angka (1), range (1-7), koma (1,3,5), atau campuran
                    // (1-3, 5). Pemisah koma / spasi / titik-koma didukung.
                    $tokens = preg_split('/[,\s;]+/', trim((string) preg_replace('/\s*-\s*/', '-', (string) $value))) ?: [];
                    $tokens = array_values(array_filter(array_map('trim', $tokens), fn ($t) => $t !== ''));
                    if ($tokens === []) {
                        $fail('Format urutan salah. Gunakan format angka (1), range (1-7), atau koma (1,3,5).');

                        return;
                    }
                    foreach ($tokens as $token) {
                        if (preg_match('/^(\d+)\s*-\s*(\d+)$/', $token, $m)) {
                            if ((int) $m[1] <= 0 || (int) $m[1] >= (int) $m[2]) {
                                $fail('Untuk range, angka pertama harus lebih kecil dari angka kedua.');

                                return;
                            }
                        } elseif (! preg_match('/^\d+$/', $token) || (int) $token <= 0) {
                            $fail('Format urutan salah. Gunakan format angka (1), range (1-7), atau koma (1,3,5).');

                            return;
                        }
                    }
                },
            ],
            'nilai' => 'nullable|string',
            'is_do' => 'nullable|in:yes,no',
            'is_pk' => 'nullable|in:yes,no',
            'is_asuransi' => 'nullable|in:yes,no',
            'is_banting' => 'nullable|in:yes,no',
        ]);

        $param = [
            'urutan' => $request->urutan,
            'nilai' => $request->nilai,
            'is_do' => $request->is_do ?? 'no',
            'is_pk' => $request->is_pk ?? 'no',
            'is_asuransi' => $request->is_asuransi ?? 'no',
            'is_banting' => $request->is_banting ?? 'no',
        ];

        $koli->update($param);

        if ($request->wantsJson()) {
            return $this->sendResponse($koli->load('items'), 'Koli updated!');
        }

        return redirect()->back()->with('success', 'Koli updated!');
    }

    public function koliShow(Request $request, Koli $koli)
    {
        $koli->load(['items.product', 'alamatBaru']);

        if ($request->wantsJson()) {
            return $this->sendResponse($koli, '');
        }

        return redirect()->back();
    }

    public function koliDestroy(Request $request, Koli $koli)
    {
        $koli->delete();

        if ($request->wantsJson()) {
            return $this->sendResponse($koli, 'Koli deleted!');
        }

        return redirect()->back()->with('success', 'Koli deleted!');
    }

    public function koliSync(Request $request, Koli $koli, DoServices $doServices)
    {
        $doRaw = $koli->alamatBaru->do;
        $doNumbers = AlamatBaru::parseDoNumbers($doRaw);
        if (empty($doNumbers)) {
            if ($request->wantsJson()) {
                return $this->sendError('Nomor DO tidak ditemukan!', 404);
            }

            return redirect()->back()->with('error', 'Nomor DO tidak ditemukan!');
        }

        $last_key = 0;
        $details = KoliItem::query()
            ->where('koli_id', $koli->id)
            ->orderBy('order')
            ->get();
        foreach ($details as $key => $item) {
            $item->update([
                'order' => $key,
            ]);
            $last_key++;
        }

        $pd_jd = [];
        $missing = [];
        $synced = [];
        foreach ($doNumbers as $doNumber) {
            $json = $doServices->getAll($doNumber, 1);
            if (count($json['records'] ?? []) === 0) {
                $missing[] = $doNumber;

                continue;
            }
            $id = intval($json['records'][0]['id']);
            $detail = $doServices->detail($id);
            $synced[] = $doNumber;

            foreach (($detail['move_ids_detail'] ?? []) as $item) {
                $lot = collect(($detail['move_line_detail'] ?? []))->filter(function ($value) use ($item) {
                    if (isset($item['product_id'][0], $value['product_id'][0])) {
                        return $item['product_id'][0] === $value['product_id'][0];
                    }
                });

                // Kelompokkan per lot/ED dan jumlahkan qty-nya: bila ada
                // lebih dari satu kelompok (maks. 2, lebih dari itu tetap
                // dikosongkan seperti sebelumnya), tampilkan qty per lot,
                // mis. "AAA Ed. 01/01/2028 (3), BBB Ed. 02/01/2028 (4)".
                $groupedLots = [];
                foreach ($lot as $line) {
                    $lotName = clean_lot_name($line['lot_id'][1] ?? '');
                    if (! $lotName) {
                        continue;
                    }

                    $edText = odoo_datetime($line['expired_date_do'] ?? '', 'd/m/Y');
                    $label = $lotName.($edText !== '' && $edText !== 'False' ? ' Ed. '.$edText : '');
                    $groupedLots[$label] = ($groupedLots[$label] ?? 0.0) + (float) ($line['qty_done'] ?? 0);
                }

                $values = '';
                if (count($groupedLots) >= 1 && count($groupedLots) <= 2) {
                    $multiple = count($groupedLots) > 1;
                    $values = collect($groupedLots)->map(function (float $qty, string $label) use ($multiple): string {
                        if (! $multiple) {
                            return $label;
                        }
                        $qtyText = rtrim(rtrim(number_format($qty, 3, '.', ''), '0'), '.');

                        return $label.' ('.$qtyText.')';
                    })->implode(', ');
                }

                preg_match('/\[(.*?)\]/', ($item['product_id'][1] ?? ''), $matches);
                if (isset($matches[1])) {
                    $pro = Product::query()->where('code', $matches[1])->first();
                    if ($pro) {
                        array_push($pd_jd, [
                            'code' => $matches[1],
                            'qty' => $item['quantity_done'].' Ea',
                            'default' => $item['product_id'][1],
                            'lot' => $values,
                        ]);
                        KoliItem::create([
                            'koli_id' => $koli->id,
                            'product_id' => $pro->id,
                            'qty' => $item['quantity_done'].' Ea',
                            'lot' => $values,
                            'order' => $last_key,
                        ]);
                        $last_key++;
                    }
                }
            }
        }

        if (empty($pd_jd)) {
            $message = 'Data DO tidak ditemukan di Odoo! ('.implode(', ', $missing).')';
            if ($request->wantsJson()) {
                return $this->sendError($message, 404);
            }

            return redirect()->back()->with('error', $message);
        }

        $message = 'Success! ('.count($synced).' DO, '.count($pd_jd).' item)';
        if (! empty($missing)) {
            $message .= ' — tak ditemukan: '.implode(', ', $missing);
        }

        if ($request->wantsJson()) {
            return $this->sendResponse(['message' => $message, 'pd_jd' => $pd_jd, 'do' => $doRaw, 'do_numbers' => $synced, 'missing' => $missing]);
        }

        return redirect()->back()->with('success', 'Success!');
    }

    public function koliDuplicate(Request $request, Koli $koli)
    {
        $koli->load(['items', 'alamatBaru']);
        $newKoli = $koli->replicate();
        $newKoli->urutan = ($koli->alamatBaru->total_koli ?? 0) + 1;
        $newKoli->save();
        foreach ($koli->items as $item) {
            $newItem = $item->replicate();
            $newItem->koli_id = $newKoli->id;
            $newItem->save();
        }

        if ($request->wantsJson()) {
            return $this->sendResponse($newKoli->load('items'), 'Koli duplicated!');
        }

        return redirect()->back()->with('success', 'Koli duplicated!');
    }

    public function koliHitung(Request $request, Koli $koli, DoServices $doServices)
    {
        $koli->load(['items.product', 'alamatBaru']);

        // Skip if koli has no items
        if ($koli->items->isEmpty()) {
            if ($request->wantsJson()) {
                return $this->sendError('Koli ini belum memiliki data barang!', 400);
            }

            return redirect()->back()->with('error', 'Koli ini belum memiliki data barang!');
        }

        // 1. Get DO numbers from alamat_baru (bisa gabungan: "A & B", "A, B")
        $doNumbers = AlamatBaru::parseDoNumbers($koli->alamatBaru->do ?? null);
        if (empty($doNumbers)) {
            if ($request->wantsJson()) {
                return $this->sendError('Nomor DO tidak ditemukan!', 404);
            }

            return redirect()->back()->with('error', 'Nomor DO tidak ditemukan!');
        }

        // 2. Fetch tiap DO dari Odoo + gabung SO lines (first-wins per kode produk)
        $soLineMap = [];
        $found = [];
        $missing = [];
        foreach ($doNumbers as $doNumber) {
            try {
                $doRecords = $doServices->getAll($doNumber, 1);
            } catch (\Throwable $th) {
                $missing[] = $doNumber;

                continue;
            }

            if (count($doRecords['records'] ?? []) === 0) {
                $missing[] = $doNumber;

                continue;
            }
            $doId = intval($doRecords['records'][0]['id']);

            // 3. Get DO detail (includes so_detail.order_line_detail)
            try {
                $doDetail = $doServices->detail($doId);
            } catch (\Throwable $th) {
                $missing[] = $doNumber;

                continue;
            }

            $found[] = $doNumber;
            foreach (($doDetail['so_detail']['order_line_detail'] ?? []) as $line) {
                $code = $line['default_code'] ?? null;
                if ($code && ! isset($soLineMap[$code])) {
                    $soLineMap[$code] = $line;
                }
            }
        }

        if (empty($found)) {
            $message = 'Data DO tidak ditemukan di Odoo! ('.implode(', ', $missing).')';
            if ($request->wantsJson()) {
                return $this->sendError($message, 404);
            }

            return redirect()->back()->with('error', $message);
        }

        // 4. Calculate value for each koli item (harga per kode dari gabungan SO)
        $totalNilai = 0;
        foreach ($koli->items as $item) {
            $productCode = $item->product->code ?? null;
            if (! $productCode || ! isset($soLineMap[$productCode])) {
                continue; // Skip if not found in SO
            }

            $soLine = $soLineMap[$productCode];
            $priceSubtotal = floatval($soLine['price_subtotal'] ?? 0);
            $productUomQty = floatval($soLine['product_uom_qty'] ?? 0);

            if ($productUomQty <= 0) {
                continue; // Avoid division by zero
            }

            // Parse koli qty from string like "3 Ea" -> 3
            $koliQty = intval(explode(' ', $item->qty ?? '0')[0]);

            $itemValue = ($priceSubtotal / $productUomQty) * $koliQty * 1.11;
            $totalNilai += $itemValue;
        }

        $nilai = (int) round($totalNilai);
        $koli->update(['nilai' => $nilai]);

        $message = 'Koli berhasil dihitung! ('.count($found).' DO)';
        if (! empty($missing)) {
            $message .= ' — DO tak ditemukan: '.implode(', ', $missing);
        }

        if ($request->wantsJson()) {
            return $this->sendResponse($koli->load('items'), $message);
        }

        return redirect()->back()->with('success', $message);
    }

    public function koliItemIndex(Request $request)
    {
        $query = KoliItem::query()->with('product');

        if ($request->filled('koli_id')) {
            $query->where('koli_id', $request->koli_id);
        }

        $data = $query->orderBy('order')->orderBy('id')->get();

        if ($request->wantsJson()) {
            return $this->sendResponse($data, '');
        }

        return redirect()->back();
    }

    public function koliItemStore(Request $request)
    {
        $this->validate($request, [
            'koli_id' => 'required|exists:kolis,id',
            'product_id' => 'required|exists:products,id',
            'qty' => 'nullable|string',
            'lot' => 'nullable|string',
            'desc' => 'nullable|string',
        ]);

        // Product dummy code 0 (Umum) tidak punya identitas sendiri: isinya adalah desc.
        if ((string) Product::findOrFail($request->product_id)->code === '0' && trim((string) $request->desc) === '') {
            throw ValidationException::withMessages(['desc' => ['Deskripsi wajib diisi untuk produk Umum (code 0).']]);
        }

        $lastOrder = KoliItem::where('koli_id', $request->koli_id)->max('order') ?? -1;

        $param = [
            'koli_id' => $request->koli_id,
            'product_id' => $request->product_id,
            'qty' => $request->qty,
            'lot' => $request->lot,
            'desc' => $request->desc,
            'order' => $lastOrder + 1,
        ];

        $item = KoliItem::create($param);

        if ($request->wantsJson()) {
            return $this->sendResponse($item->load('product'), 'Item created!');
        }

        return redirect()->back()->with('success', 'Item created!');
    }

    public function koliItemUpdate(Request $request, KoliItem $koliItem)
    {
        $this->validate($request, [
            'qty' => 'nullable|string',
            'lot' => 'nullable|string',
            'desc' => 'nullable|string',
        ]);

        if ((string) $koliItem->product->code === '0' && trim((string) $request->desc) === '') {
            throw ValidationException::withMessages(['desc' => ['Deskripsi wajib diisi untuk produk Umum (code 0).']]);
        }

        $param = [
            'qty' => $request->qty,
            'lot' => $request->lot,
            'desc' => $request->desc,
        ];

        $koliItem->update($param);

        if ($request->wantsJson()) {
            return $this->sendResponse($koliItem->load('product'), 'Item updated!');
        }

        return redirect()->back()->with('success', 'Item updated!');
    }

    public function koliItemShow(Request $request, KoliItem $koliItem)
    {
        $koliItem->load(['product', 'koli']);

        if ($request->wantsJson()) {
            return $this->sendResponse($koliItem, '');
        }

        return redirect()->back();
    }

    public function koliItemDestroy(Request $request, KoliItem $koliItem)
    {
        $koliItem->delete();

        if ($request->wantsJson()) {
            return $this->sendResponse($koliItem, 'Item deleted!');
        }

        return redirect()->back()->with('success', 'Item deleted!');
    }

    public function koliItemOrder(Request $request, KoliItem $koliItem)
    {
        $this->validate($request, [
            'type' => 'required|in:up,down',
        ]);

        $currentOrder = $koliItem->order;
        $koliId = $koliItem->koli_id;

        if ($request->type === 'up') {
            $swapItem = KoliItem::where('koli_id', $koliId)
                ->where('order', '<', $currentOrder)
                ->orderBy('order', 'desc')
                ->first();

            if ($swapItem) {
                $tempOrder = $swapItem->order;
                $swapItem->update(['order' => $currentOrder]);
                $koliItem->update(['order' => $tempOrder]);
            }
        } else {
            $swapItem = KoliItem::where('koli_id', $koliId)
                ->where('order', '>', $currentOrder)
                ->orderBy('order', 'asc')
                ->first();

            if ($swapItem) {
                $tempOrder = $swapItem->order;
                $swapItem->update(['order' => $currentOrder]);
                $koliItem->update(['order' => $tempOrder]);
            }
        }

        if ($request->wantsJson()) {
            return $this->sendResponse($koliItem, 'Order updated!');
        }

        return redirect()->back()->with('success', 'Order updated!');
    }

    public function koliItemClearLot(Request $request, KoliItem $koliItem)
    {
        $koliItem->update(['lot' => null]);

        if ($request->wantsJson()) {
            return $this->sendResponse($koliItem, 'Lot cleared!');
        }

        return redirect()->back()->with('success', 'Lot cleared!');
    }

    public function koliItemFromDoIt(Request $request)
    {
        $this->validate($request, [
            'koli_id' => 'required|exists:kolis,id',
            'product_code' => 'required|exists:products,code',
            'lot' => 'nullable|string',
            'qty' => 'required|string',
        ]);

        $prod = Product::where('code', $request->product_code)->firstOrFail();
        $lastOrder = KoliItem::where('koli_id', $request->koli_id)->max('order') ?? -1;

        $item = KoliItem::create([
            'koli_id' => $request->koli_id,
            'product_id' => $prod->id,
            'lot' => $request->lot,
            'qty' => $request->qty,
            'order' => $lastOrder + 1,
        ]);

        if ($request->wantsJson()) {
            return $this->sendResponse($item, 'Item Added!');
        }

        return redirect()->back()->with('success', 'Item Added!');
    }
}
