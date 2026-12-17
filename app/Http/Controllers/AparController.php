<?php

namespace App\Http\Controllers;

use App\Models\Apar;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AparController extends Controller
{
    public function __construct()
    {
        $this->middleware('env_auth')->only([
            'store',
            'duplicate',
            'update',
            'destroy',
            'destroy_batch',
        ]);
    }

    public function index(Request $request): Response|JsonResponse
    {
        if ($this->isApi($request)) {
            $perPage = min((int) $request->input('per_page', 25), 200);
            $page = max((int) $request->input('page', 1), 1);

            $query = $this->applySearch(
                Apar::query(),
                $request->filled('search') ? $request->string('search')->toString() : null
            );

            $total = (clone $query)->count();

            // Default urut area; kolom tabel bisa di-sort via sort/direction.
            // expired adalah kolom hitungan (jadwal + masa bulan), bukan kolom DB.
            $sort = (string) $request->input('sort', '');
            $direction = strtolower((string) $request->input('direction', 'asc')) === 'desc' ? 'desc' : 'asc';

            if (in_array($sort, ['area', 'jadwal', 'masa', 'isi', 'jenis'], true)) {
                $query->orderBy($sort, $direction);
            } elseif ($sort === 'expired') {
                $expiredExpression = DB::connection()->getDriverName() === 'sqlite'
                    ? "date(jadwal, '+' || masa || ' months')"
                    : 'date_add(jadwal, interval masa month)';
                $query->orderByRaw("({$expiredExpression}) {$direction}");
            } else {
                $query->orderBy('area');
            }

            $data = $query->orderBy('jadwal')
                ->orderBy('id')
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

        return Inertia::render('Apar/Index', [
            'title' => 'APAR',
            'filters' => $request->only(['search', 'page']),
        ]);
    }

    /**
     * Statistik APAR untuk card ringkasan di halaman index:
     * total, sudah expired, expired < 3 bulan lagi, dan rincian per area.
     */
    public function stats(): JsonResponse
    {
        $today = now()->startOfDay();
        $soonLimit = $today->copy()->addMonthsNoOverflow(3);

        $total = 0;
        $expiredCount = 0;
        $expiringSoonCount = 0;
        $areas = [];

        foreach (Apar::query()->get(['area', 'jadwal', 'masa']) as $apar) {
            $total++;

            $areaName = (string) ($apar->area ?? '');
            $areas[$areaName] ??= [
                'area' => $areaName,
                'total' => 0,
                'expired' => 0,
                'expiring_soon' => 0,
            ];
            $areas[$areaName]['total']++;

            if (! $apar->jadwal) {
                continue;
            }

            $expiredAt = $apar->jadwal->copy()
                ->addMonthsNoOverflow(max((int) ($apar->masa ?? 0), 0))
                ->startOfDay();

            if ($expiredAt < $today) {
                $expiredCount++;
                $areas[$areaName]['expired']++;
            } elseif ($expiredAt < $soonLimit) {
                $expiringSoonCount++;
                $areas[$areaName]['expiring_soon']++;
            }
        }

        $areaList = array_values($areas);
        usort($areaList, fn ($a, $b) => strcasecmp($a['area'], $b['area']));

        return response()->json([
            'data' => [
                'total' => $total,
                'expired' => $expiredCount,
                'expiring_soon' => $expiringSoonCount,
                'areas' => $areaList,
            ],
        ]);
    }

    /**
     * JSON: semua APAR hasil filter untuk tampilan grouping per area
     * (tanpa paging, urut area lalu jadwal agar pengelompokan di frontend
     * stabil). `search` mengikuti filter tabel yang sama.
     */
    public function grouped(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $data = $this->applySearch(
            Apar::query(),
            $validated['search'] ?? null
        )
            ->orderBy('area')
            ->orderBy('jadwal')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $data,
            'total' => $data->count(),
        ]);
    }

    /**
     * Form pemeriksaan APAR untuk dicetak (Blade, di luar Inertia).
     * Baris tanggal pemeriksaan bulanan dari jadwal sampai expired
     * (masa dalam bulan, inklusif di kedua ujung). Jumlah baris
     * minimal 25 mengikuti template (row 12-36, sisanya kosong);
     * masa lebih dari 24 bulan menambah baris manual di luar template.
     */
    public function print(Apar $apar): View
    {
        $forms = [$this->printData($apar)];

        return view('apar.print', compact('forms'));
    }

    /**
     * Cetak bulk: satu halaman print berisi form tiap APAR terpilih
     * (urutan mengikuti ids pada URL), tiap form mulai halaman baru.
     */
    public function printBulk(Request $request): View|RedirectResponse
    {
        $ids = $this->selectedIds($request);

        if ($ids->isEmpty()) {
            return redirect()->route('apars.index')
                ->with('error', 'Pilih minimal 1 data APAR untuk dicetak.');
        }

        if ($ids->count() > 200) {
            return redirect()->route('apars.index')
                ->with('error', 'Maksimal 200 data APAR untuk satu kali cetak.');
        }

        $records = $this->aparsInIdOrder($ids);

        if ($records->isEmpty()) {
            return redirect()->route('apars.index')
                ->with('error', 'Data APAR tidak ditemukan.');
        }

        $forms = $records->map(fn (Apar $apar) => $this->printData($apar))->all();

        return view('apar.print', compact('forms'));
    }

    /**
     * @return array{apar: Apar, expired: Carbon|null, checkDates: array<int, Carbon>, totalRows: int}
     */
    private function printData(Apar $apar): array
    {
        $expired = $apar->expired ? Carbon::parse($apar->expired) : null;
        $checkDates = [];

        if ($apar->jadwal) {
            $totalMonths = max((int) ($apar->masa ?? 0), 0);
            for ($i = 0; $i <= $totalMonths; $i++) {
                $checkDates[] = $apar->jadwal->copy()->addMonthsNoOverflow($i);
            }
        }

        $totalRows = max(count($checkDates), 25);

        return compact('apar', 'expired', 'checkDates', 'totalRows');
    }

    /**
     * @return Collection<int, int>
     */
    private function selectedIds(Request $request): Collection
    {
        return collect(explode(',', (string) $request->query('ids', '')))
            ->map(fn ($value) => (int) trim($value))
            ->filter(fn ($value) => $value > 0)
            ->unique()
            ->values();
    }

    /**
     * @param  Collection<int, int>  $ids
     * @return Collection<int, Apar>
     */
    private function aparsInIdOrder(Collection $ids): Collection
    {
        return Apar::whereIn('id', $ids)->get()
            ->sortBy(fn (Apar $apar) => $ids->search($apar->id))
            ->values();
    }

    private function applySearch(Builder $query, ?string $search): Builder
    {
        if ($search === null || $search === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($search) {
            $q->where('area', 'like', "%{$search}%")
                ->orWhere('jenis', 'like', "%{$search}%")
                ->orWhere('desc', 'like', "%{$search}%");
        });
    }

    /**
     * Download Excel bulk: satu workbook dari template master_apar.xlsx,
     * satu sheet per APAR terpilih (urutan mengikuti ids pada URL).
     * Template di-load read-only dan tidak pernah diubah di disk.
     */
    public function exportExcel(Request $request): RedirectResponse|BinaryFileResponse
    {
        $ids = $this->selectedIds($request);

        if ($ids->isEmpty()) {
            return redirect()->route('apars.index')
                ->with('error', 'Pilih minimal 1 data APAR untuk diunduh.');
        }

        if ($ids->count() > 200) {
            return redirect()->route('apars.index')
                ->with('error', 'Maksimal 200 data APAR untuk satu kali download.');
        }

        $records = $this->aparsInIdOrder($ids);

        if ($records->isEmpty()) {
            return redirect()->route('apars.index')
                ->with('error', 'Data APAR tidak ditemukan.');
        }

        $templatePath = public_path('master/apar/master_apar.xlsx');
        if (! is_file($templatePath)) {
            abort(500, 'Template master_apar.xlsx tidak ditemukan.');
        }

        $workbook = IOFactory::load($templatePath);
        $templateSheet = $workbook->getSheet(0);
        $usedTitles = [];

        foreach ($records as $index => $record) {
            // Sheet pertama memakai sheet template apa adanya; sheet
            // berikutnya copy() dari template yang masih murni di
            // workbook yang sama agar style/gambar ikut terbawa.
            $sheet = $index === 0 ? $templateSheet : $templateSheet->copy();
            $sheet->setTitle($this->sheetTitle($record, $usedTitles));
            if ($index > 0) {
                $workbook->addSheet($sheet);
            }

            $sheet->setCellValue('E7', $record->lokasi);

            $expiredAt = $record->expired ? Carbon::parse($record->expired) : null;
            $sheet->setCellValue('E8', $record->jadwal && $expiredAt
                ? $record->jadwal->format('d/m/Y').' - '.$expiredAt->format('d/m/Y')
                : '');

            $totalMonths = max((int) ($record->masa ?? 0), 0);

            // Baris template berborder sampai row 36; masa > 24 bulan
            // menambah baris manual dengan style border yang sama.
            for ($excelRow = 37; $excelRow <= 12 + $totalMonths; $excelRow++) {
                foreach (range('A', 'K') as $column) {
                    $sheet->duplicateStyle($sheet->getStyle($column.'36'), $column.$excelRow);
                }
            }

            if ($record->jadwal) {
                for ($i = 0; $i <= $totalMonths; $i++) {
                    $excelRow = 12 + $i;
                    $sheet->setCellValue('A'.$excelRow, $i + 1);
                    $sheet->setCellValue('B'.$excelRow, $record->jadwal->copy()->addMonthsNoOverflow($i)->format('d/m/Y'));
                }
            }
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'apar-excel-');
        (new XlsxWriter($workbook))->save($tempPath);

        return response()->download($tempPath, 'pemeriksaan-apar-'.now()->format('YmdHis').'.xlsx')
            ->deleteFileAfterSend(true);
    }

    /**
     * Nama sheet dari area: karakter terlarang Excel (\ / ? * [ ] :)
     * diganti _, dipotong maks 31 karakter, dan dibuat unik dengan
     * sufiks " (2)", " (3)", dst bila area sama.
     *
     * @param  array<string, bool>  $usedTitles
     */
    private function sheetTitle(Apar $apar, array &$usedTitles): string
    {
        $title = trim(str_replace(['\\', '/', '?', '*', '[', ']', ':'], '_', $apar->area ?? ''), "' ");
        if ($title === '') {
            $title = 'APAR '.$apar->id;
        }
        $title = mb_substr($title, 0, 31);

        $base = $title;
        $suffixNumber = 2;
        while (isset($usedTitles[mb_strtolower($title)])) {
            $suffix = ' ('.$suffixNumber.')';
            $title = mb_substr($base, 0, 31 - mb_strlen($suffix)).$suffix;
            $suffixNumber++;
        }

        $usedTitles[mb_strtolower($title)] = true;

        return $title;
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $apar = Apar::create($this->validatedData($request));

        if ($this->isApi($request)) {
            return $this->sendResponse($apar, 'APAR berhasil ditambahkan.');
        }

        return redirect()->route('apars.index')->with('success', 'APAR berhasil ditambahkan.');
    }

    public function update(Request $request, Apar $apar): JsonResponse|RedirectResponse
    {
        $apar->update($this->validatedData($request));

        if ($this->isApi($request)) {
            return $this->sendResponse($apar->fresh(), 'APAR berhasil diperbarui.');
        }

        return redirect()->route('apars.index')->with('success', 'APAR berhasil diperbarui.');
    }

    public function duplicate(Request $request, Apar $apar): JsonResponse|RedirectResponse
    {
        $copy = $apar->replicate();
        $copy->save();

        if ($this->isApi($request)) {
            return $this->sendResponse($copy->fresh(), 'APAR berhasil diduplikasi.');
        }

        return redirect()->route('apars.index')->with('success', 'APAR berhasil diduplikasi.');
    }

    public function destroy(Request $request, Apar $apar): JsonResponse|RedirectResponse
    {
        $apar->delete();

        if ($this->isApi($request)) {
            return $this->sendResponse($apar, 'APAR berhasil dihapus.');
        }

        return redirect()->route('apars.index')->with('success', 'APAR berhasil dihapus.');
    }

    public function destroy_batch(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer', 'exists:apars,id'],
        ]);

        $deleted = Apar::whereIn('id', $data['ids'])->delete();

        if ($this->isApi($request)) {
            return $this->sendResponse(['deleted_count' => $deleted], 'APAR berhasil dihapus.');
        }

        return redirect()->route('apars.index')->with('success', 'APAR berhasil dihapus.');
    }

    /**
     * @return array{area: string, jadwal: string, masa: int, isi: int, jenis: string|null, desc: string|null}
     */
    private function validatedData(Request $request): array
    {
        $data = $request->validate([
            'area' => ['required', 'string', 'max:50'],
            'jadwal' => ['required', 'date_format:Y-m-d'],
            'masa' => ['nullable', 'integer', 'min:0'],
            'isi' => ['nullable', 'integer', 'min:0'],
            'jenis' => ['nullable', 'string', 'max:50'],
            'desc' => ['nullable', 'string', 'max:255'],
        ]);

        $data['masa'] = (int) ($data['masa'] ?? 0);
        $data['isi'] = (int) ($data['isi'] ?? 0);
        $data['jenis'] = $data['jenis'] ?? null;
        $data['desc'] = $data['desc'] ?? null;

        return $data;
    }
}
