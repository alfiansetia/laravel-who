<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HasPaginatedJson;
use App\Http\Requests\Bast\ReorderDetailBastRequest;
use App\Http\Requests\Bast\StoreBastRequest;
use App\Http\Requests\Bast\StoreDetailBastRequest;
use App\Http\Requests\Bast\UpdateDetailBastRequest;
use App\Models\Bast;
use App\Models\DetailBast;
use App\Models\Kargan;
use App\Models\Product;
use App\Services\DoServices;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use PhpOffice\PhpWord\TemplateProcessor;
use ZipArchive;

class BastController extends Controller
{
    use HasPaginatedJson;

    public function __construct()
    {
        $this->middleware('env_auth')->only(['destroy', 'destroy_batch']);
    }

    /**
     * Display a listing of the resource.
     *
     * @return Response
     */
    public function index(Request $request)
    {
        if ($this->isApi($request)) {
            $query = Bast::query();

            if ($request->filled('search')) {
                $keyword = $request->search;
                $query->where(function ($q) use ($keyword) {
                    $q->where('do', 'like', "%{$keyword}%")
                        ->orWhere('name', 'like', "%{$keyword}%")
                        ->orWhere('city', 'like', "%{$keyword}%")
                        ->orWhere('address', 'like', "%{$keyword}%")
                        ->orWhere('no', 'like', "%{$keyword}%");
                });
            }

            if ($request->filled('product_id')) {
                $productId = (int) $request->input('product_id');
                $query->whereHas('details', fn ($q) => $q->where('product_id', $productId));
            }

            return $this->paginatedJson($request, $query, ['id', 'no', 'do', 'name', 'city', 'address', 'created_at']);
        }

        return Inertia::render('Bast/Index', [
            'title' => 'List BAST',
            'filters' => $request->only(['search', 'page', 'product_id']),
            'products' => Product::query()->select('id', 'code', 'name')->orderBy('code')->get(),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return Response
     */
    public function create()
    {
        $products = Product::query()->select('id', 'code', 'name')->orderBy('code')->get();

        return Inertia::render('Bast/Create', [
            'title' => 'Create BAST',
            'products' => $products,
            'nextNo' => Bast::nextNo(),
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @return Response
     */
    public function edit(Bast $bast)
    {
        $products = Product::query()->select('id', 'code', 'name')->orderBy('code')->get();
        $data = $bast->load('details.product');

        return Inertia::render('Bast/Edit', [
            'title' => 'Edit BAST',
            'bast' => $data,
            'products' => $products,
        ]);
    }

    public function show(Request $request, Bast $bast)
    {
        // Jangan tulis saat GET (write-on-read bikin N query + race).
        // Order diperbaiki via detailOrder / command backfill, bukan di show.
        $detail = $bast->load('details.product');

        if ($this->isApi($request)) {
            return $this->sendResponse($detail, 'Success!');
        }

        return redirect()->route('basts.edit', $bast);
    }

    public function store(StoreBastRequest $request)
    {
        $validated = $request->validated();
        $bast = Bast::createWithNextNo($validated);

        if ($this->isApi($request)) {
            return $this->sendResponse($bast, 'Created!');
        }

        return redirect()->route('basts.index')->with('success', 'Created!');
    }

    public function update(StoreBastRequest $request, Bast $bast)
    {
        $bast->update($request->validated());

        if ($this->isApi($request)) {
            return $this->sendResponse($bast, 'Updated!');
        }

        return redirect()->route('basts.index')->with('success', 'Updated!');
    }

    public function destroy(Request $request, Bast $bast)
    {
        $bast->delete();

        if ($this->isApi($request)) {
            return $this->sendResponse($bast, 'Deleted!');
        }

        return redirect()->route('basts.index')->with('success', 'Deleted!');
    }

    public function destroy_batch(Request $request)
    {
        $this->validate($request, [
            'ids' => 'required|array',
            'ids.*' => 'integer|exists:basts,id',
        ]);
        $deleted = Bast::whereIn('id', $request->ids)->delete();

        if ($this->isApi($request)) {
            return $this->sendResponse([
                'deleted_count' => $deleted,
            ], 'Bast deleted successfully.');
        }

        return redirect()->route('basts.index')->with('success', 'Bast deleted successfully.');
    }

    public function sync(Request $request, Bast $bast, DoServices $doServices)
    {
        $id = 0;
        $do = $bast->do;
        $json = Cache::remember('odoo:do:list:'.$do, 300, fn () => $doServices->getAll($do));
        if (count($json['records'] ?? []) > 0) {
            $id = intval($json['records'][0]['id']);
        }
        $detail = Cache::remember('odoo:do:detail:'.$id, 300, fn () => $doServices->detail($id));
        $pd_jd = [];
        foreach (($detail['move_ids_detail'] ?? []) as $item) {
            $lot = collect(($detail['move_line_detail'] ?? []))->filter(function ($value) use ($item) {
                if (isset($item['product_id'][0], $value['product_id'][0])) {
                    return $item['product_id'][0] === $value['product_id'][0];
                }
            });

            if ($lot->count() <= 10) {
                $values = $lot->map(function ($item) {
                    $lot = clean_lot_name($item['lot_id'][1] ?? '');
                    $ed = $item['expired_date_do'] ?? '';
                    if ($lot && $ed) {
                        $ed = odoo_datetime($ed, 'd/m/Y');

                        return $lot.' Ed. '.$ed;
                    } elseif ($lot) {
                        return $lot;
                    }

                    return null;
                })->filter()->unique()->values()->implode(', ');
            } else {
                $values = '';
            }

            preg_match('/\[(.*?)\]/', $item['product_id'][1], $matches);
            if (isset($matches[1])) {
                $codes[] = $matches[1];
                $pending[] = ['item' => $item, 'code' => $matches[1], 'lot' => $values];
            }
        }

        // Satu query untuk semua kode (hindari N+1 Product::where dalam loop).
        $productsByCode = Product::query()->whereIn('code', $codes ?? [])->get()->keyBy('code');
        foreach ($pending ?? [] as $row) {
            $pro = $productsByCode->get($row['code']);
            if ($pro) {
                $item = $row['item'];
                $values = $row['lot'];
                array_push($pd_jd, [
                    'code' => $row['code'],
                    'qty' => $item['quantity_done'],
                    'satuan' => 'EA',
                    'default' => $item['product_id'][1],
                    'lot' => $values,
                ]);
                DetailBast::create([
                    'product_id' => $pro->id,
                    'bast_id' => $bast->id,
                    'qty' => $item['quantity_done'],
                    'satuan' => 'EA',
                    'lot' => $values,
                ]);
            }
        }

        if ($this->isApi($request)) {
            return $this->sendResponse(['message' => 'Success!', 'pd_jd' => $pd_jd, 'do' => $do, 'detail' => $detail]);
        }

        return redirect()->back()->with('success', 'Success!');
    }

    public function download(Request $request, Bast $bast)
    {
        $bast->load('details.product');

        if ($request->type == 'training') {
            $path = $this->training($bast);
        } elseif ($request->type == 'bast') {
            $path = $this->bast($bast);
        } else {
            $path = $this->tanda_terima($bast);
        }

        return response()->download($path)->deleteFileAfterSend();
    }

    public function downloadZip(Request $request, Bast $bast)
    {
        $bast->load('details.product');

        // Format nama file: "no. do (name)", contoh "178. CENT_OUT_18880 (RSUD)".
        $prefix = $bast->no ? $bast->no.'. ' : '';
        $filename = "{$prefix}{$bast->do} ({$bast->name})";
        $safeFilename = preg_replace('/[\/\\\\\:\*\?"<>\|]/', '_', $filename);
        $zipName = $safeFilename.'.zip';
        $zipPath = storage_path('app/'.$zipName);

        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            $files = [
                $this->tanda_terima($bast),
                $this->training($bast),
                $this->bast($bast),
            ];

            foreach ($files as $file) {
                if (File::exists($file)) {
                    $zip->addFile($file, basename($file));
                }
            }
            $zip->close();

            // Hapus file docx sementara setelah dimasukkan ke ZIP
            foreach ($files as $file) {
                if (File::exists($file)) {
                    File::delete($file);
                }
            }

            return response()->download($zipPath)->deleteFileAfterSend();
        }

        if ($this->isApi($request)) {
            return $this->sendResponse(null, 'Gagal membuat file ZIP');
        }

        return redirect()->back()->with('error', 'Gagal membuat file ZIP');
    }

    public function downloadCombined(Request $request, Bast $bast)
    {
        $bast->load('details.product');

        $files = [
            $this->tanda_terima($bast),
            $this->training($bast),
            $this->bast($bast),
        ];

        // Format nama file: "no. do (name)", contoh "178. CENT_OUT_18880 (RSUD)".
        $prefix = $bast->no ? $bast->no.'. ' : '';
        $filename = "{$prefix}Gabungan_{$bast->do}_{$bast->name}";
        $safeFilename = preg_replace('/[\/\\\\\:\*\?"<>\|]/', '_', $filename);
        $mergedPath = storage_path('app/'.$safeFilename.'.docx');
        $this->mergeDocxBodies($files, $mergedPath);

        // Hapus file docx sementara setelah digabung
        foreach ($files as $file) {
            if (File::exists($file)) {
                File::delete($file);
            }
        }

        return response()->download($mergedPath)->deleteFileAfterSend();
    }

    public function print(Request $request, Bast $bast)
    {
        $type = $request->input('type', 'tanda_terima');
        $data = $bast->load('details.product');
        if ($type == 'tanda_terima') {
            return view('bast.print.tanda_terima', compact(['data', 'type']));
        } elseif ($type == 'training') {
            return view('bast.print.training', compact(['data', 'type']));
        } else {
            return view('bast.print.bast', compact(['data', 'type']));
        }
    }

    public function detailIndex(Request $request)
    {
        $data = DetailBast::query()
            ->with('product')
            ->filter($request->only(['bast_id']))
            ->orderBy('order', 'asc')
            ->get();

        return $this->sendResponse($data);
    }

    public function detailStore(StoreDetailBastRequest $request)
    {
        $validated = $request->validated();
        $lastOrder = DetailBast::where('bast_id', $validated['bast'])->max('order') ?? -1;

        $data = DetailBast::create([
            'bast_id' => $validated['bast'],
            'product_id' => $validated['product'],
            'qty' => $validated['qty'],
            'lot' => $validated['lot'] ?? null,
            'satuan' => $validated['satuan'],
            'order' => $lastOrder + 1,
            'is_kelengkapan' => $validated['is_kelengkapan'] ?? false,
        ]);

        if ($this->isApi($request)) {
            return $this->sendResponse($data, 'Created!');
        }

        return redirect()->back()->with('success', 'Created!');
    }

    public function detailShow(Request $request, DetailBast $detail_bast)
    {
        $data = $detail_bast->load('product');

        if ($this->isApi($request)) {
            return $this->sendResponse($data);
        }

        return redirect()->back();
    }

    public function detailUpdate(UpdateDetailBastRequest $request, DetailBast $detail_bast)
    {
        $detail_bast->update($request->validated());

        if ($this->isApi($request)) {
            return $this->sendResponse($detail_bast, 'Updated!');
        }

        return redirect()->back()->with('success', 'Updated!');
    }

    public function detailDestroy(Request $request, DetailBast $detail_bast)
    {
        $detail_bast->delete();

        if ($this->isApi($request)) {
            return $this->sendResponse($detail_bast, 'Deleted!');
        }

        return redirect()->back()->with('success', 'Deleted!');
    }

    public function detailOrder(ReorderDetailBastRequest $request, DetailBast $detail_bast)
    {

        try {
            DB::beginTransaction();

            $bastId = $detail_bast->bast_id;

            // Re-index all items to ensure unique sequential orders
            $items = DetailBast::where('bast_id', $bastId)
                ->orderBy('order', 'asc')
                ->orderBy('id', 'asc')
                ->lockForUpdate() // Lock rows to prevent race conditions
                ->get();

            foreach ($items as $index => $item) {
                $item->update(['order' => $index]);
            }

            // Refresh current item to get updated order
            $detail_bast->refresh();
            $currentOrder = $detail_bast->order;

            if ($request->type === 'up') {
                $swapItem = DetailBast::where('bast_id', $bastId)
                    ->where('order', '<', $currentOrder)
                    ->orderBy('order', 'desc')
                    ->first();

                if ($swapItem) {
                    $tempOrder = $swapItem->order;
                    $swapItem->update(['order' => $currentOrder]);
                    $detail_bast->update(['order' => $tempOrder]);
                }
            } else {
                $swapItem = DetailBast::where('bast_id', $bastId)
                    ->where('order', '>', $currentOrder)
                    ->orderBy('order', 'asc')
                    ->first();

                if ($swapItem) {
                    $tempOrder = $swapItem->order;
                    $swapItem->update(['order' => $currentOrder]);
                    $detail_bast->update(['order' => $tempOrder]);
                }
            }

            DB::commit();

            if ($this->isApi($request)) {
                return $this->sendResponse($detail_bast->load('product'), 'Order updated!');
            }

            return redirect()->back()->with('success', 'Order updated!');
        } catch (\Throwable $th) {
            DB::rollBack();
            Log::error('Bast detailOrder gagal', ['bast_id' => $bastId, 'message' => $th->getMessage()]);

            if ($this->isApi($request)) {
                return $this->sendError('Gagal memperbarui urutan. Silakan coba lagi.');
            }

            return redirect()->back()->with('error', 'Gagal memperbarui urutan. Silakan coba lagi.');
        }
    }

    public function detailKargan(Request $request, DetailBast $detail_bast)
    {
        $last = Kargan::generateNumber();
        $product = $detail_bast->product;
        $newkargan = Kargan::create([
            'product_id' => $product->id,
            'date' => date('Y-m-d'),
            'number' => $last,
            'sn' => $detail_bast->lot,
            'masa' => Kargan::getDefaultMasaAttribute(),
            'pic' => Kargan::getDefaultPicAttribute(),
        ]);

        if ($this->isApi($request)) {
            return $this->sendResponse($newkargan, 'Kargan created!');
        }

        return redirect()->back()->with('success', 'Kargan created!');
    }

    /**
     * Gabung N docx jadi 1 file: body digabung dengan page break
     * antar dokumen. Pola sama seperti KarganController — header/footer
     * dan styles mengikuti dokumen pertama (Tanda Terima).
     */
    private function mergeDocxBodies(array $files, string $output): void
    {
        $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        copy($files[0], $output);

        foreach (array_slice($files, 1) as $file) {
            $this->appendDocxBody($output, $file, $wordNs);
        }
    }

    private function appendDocxBody(string $basePath, string $appendPath, string $wordNs): void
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

        // Page break sebelum isi dokumen berikutnya.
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

    /**
     * Kelompokkan item untuk dokumen: utama (is_kelengkapan=false) lebih dulu,
     * item kelengkapan di bawahnya. Urutan relatif tiap kelompok mengikuti
     * urutan `order` dari relasi details.
     *
     * @return array{0: Collection, 1: Collection}
     */
    private function groupedDetails(Bast $bast): array
    {
        return [
            $bast->details->reject->is_kelengkapan,
            $bast->details->filter->is_kelengkapan,
        ];
    }

    private function docxItemText(DetailBast $item): string
    {
        $lot = ! empty($item->lot) ? ('SN/Lot : '.$item->lot) : '';

        return $item->qty.' ('.ucfirst(trim(terbilang($item->qty))).') '.$item->satuan.' '.$item->product->name.' ('.$item->product->code.') '.$lot.'.';
    }

    /**
     * Baris item Docx: numbering (tanda terima) mulai dari 1 lagi setelah
     * heading "Kelengkapan", atau bullet (training/bast) mengikuti template.
     *
     * @return array<int, array{items: string}>
     */
    private function docxItems(Bast $bast, bool $numbered): array
    {
        [$utama, $kelengkapan] = $this->groupedDetails($bast);

        $items = [];
        $no = 1;
        foreach ($utama as $item) {
            $prefix = $numbered ? $no++.'. ' : '• ';
            $items[] = ['items' => htmlspecialchars($prefix.$this->docxItemText($item))];
        }

        if ($kelengkapan->isNotEmpty()) {
            $items[] = ['items' => 'Kelengkapan Unit :'];
            $no = 1;
            foreach ($kelengkapan as $item) {
                $prefix = $numbered ? $no++.'. ' : '• ';
                $items[] = ['items' => htmlspecialchars($prefix.$this->docxItemText($item))];
            }
        }

        return $items;
    }

    private function tanda_terima(Bast $bast)
    {
        $file = public_path('master/tanda_terima.docx');
        $items = $this->docxItems($bast, true);
        $template = new TemplateProcessor($file);
        $template->setValue('name', htmlspecialchars($bast->name));
        $template->setValue('city', htmlspecialchars($bast->city));
        $template->cloneBlock('item_block', 0, true, false, $items);
        $prefix = $bast->no ? $bast->no.'. ' : '';
        $filename = "{$prefix}Tanda_Terima_{$bast->do}_{$bast->name}";
        $safeFilename = preg_replace('/[\/\\\\\:\*\?"<>\|]/', '_', $filename);
        $path = storage_path('app/'.$safeFilename.'.docx');
        $template->saveAs($path);

        return $path;
    }

    private function training(Bast $bast)
    {
        $file = public_path('master/training.docx');
        $items = $this->docxItems($bast, false);
        $template = new TemplateProcessor($file);
        $template->setValue('name', htmlspecialchars($bast->name));
        $template->setValue('city', htmlspecialchars($bast->city));
        $template->cloneBlock('item_block', 0, true, false, $items);
        $prefix = $bast->no ? $bast->no.'. ' : '';
        $filename = "{$prefix}Training_{$bast->do}_{$bast->name}";
        $safeFilename = preg_replace('/[\/\\\:\*\?"<>\|]/', '_', $filename);
        $path = storage_path('app/'.$safeFilename.'.docx');
        $template->saveAs($path);

        return $path;
    }

    private function bast(Bast $bast)
    {
        $file = public_path('master/bast.docx');
        $items = $this->docxItems($bast, false);
        $template = new TemplateProcessor($file);
        $template->setValue('name', htmlspecialchars($bast->name));
        $template->setValue('city', htmlspecialchars($bast->city));
        $template->setValue('address', htmlspecialchars($bast->address));
        $template->cloneBlock('item_block', 0, true, false, $items);
        $prefix = $bast->no ? $bast->no.'. ' : '';
        $filename = "{$prefix}BAST_{$bast->do}_{$bast->name}";
        $safeFilename = preg_replace('/[\/\\\:\*\?"<>\|]/', '_', $filename);
        $path = storage_path('app/'.$safeFilename.'.docx');
        $template->saveAs($path);

        return $path;
    }
}
