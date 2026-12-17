<?php

namespace App\Http\Controllers;

use App\Models\PestControl;
use App\Services\PestControlFileStorage;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PestControlController extends Controller
{
    public function __construct()
    {
        $this->middleware('env_auth')->only([
            'store',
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
                PestControl::query(),
                $request->filled('search') ? trim($request->string('search')->toString()) : null
            );

            $total = (clone $query)->count();

            // Terbaru dulu: tanggal desc, lalu id desc (tie-break tanggal sama).
            $data = $query->orderByDesc('date')
                ->orderByDesc('id')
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

        return Inertia::render('PestControl/Index', [
            'title' => 'Pest Control',
            'filters' => $request->only(['search', 'page', 'year']),
        ]);
    }

    /**
     * JSON: semua record pada satu tahun untuk tampilan kalender tahunan
     * (tanpa paging, urut tanggal naik agar pengelompokan bulan/tanggal
     * di frontend stabil). `search` mengikuti filter tabel yang sama.
     */
    public function calendar(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'between:1970,2100'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $year = (int) ($validated['year'] ?? now()->year);

        $data = $this->applySearch(
            PestControl::query()->whereYear('date', $year),
            isset($validated['search']) ? trim($validated['search']) : null
        )
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $data,
            'year' => $year,
            'total' => $data->count(),
        ]);
    }

    /**
     * JSON: data record. Non-JSON: stream file lampiran dari S3/R2 (inline).
     */
    public function show(Request $request, PestControl $pest_control): JsonResponse|HttpResponse|StreamedResponse
    {
        if ($this->isApi($request)) {
            return $this->sendResponse($pest_control, 'Success!');
        }

        if (! $pest_control->attachment) {
            abort(404, 'File tidak ada.');
        }

        $contents = PestControlFileStorage::get($pest_control->attachment);
        if ($contents === null) {
            abort(404, 'File tidak ditemukan di S3/R2.');
        }

        return response($contents, 200, [
            'Content-Type' => PestControlFileStorage::mime($pest_control->attachment),
            'Content-Disposition' => 'inline; filename="'.$pest_control->attachment.'"',
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $data = $this->validatedData($request);
        $data['attachment'] = $request->hasFile('attachment')
            ? $this->storeAttachment($request, $data['date'], $data['area'] ?? null)
            : null;
        unset($data['remove_attachment']);

        $pestControl = PestControl::create($data);

        if ($this->isApi($request)) {
            return $this->sendResponse($pestControl, 'Pest Control berhasil ditambahkan.');
        }

        return redirect()->route('pest_controls.index')->with('success', 'Pest Control berhasil ditambahkan.');
    }

    public function update(Request $request, PestControl $pest_control): JsonResponse|RedirectResponse
    {
        $data = $this->validatedData($request);
        $removeAttachment = ! empty($data['remove_attachment']);
        unset($data['attachment'], $data['remove_attachment']);

        if ($request->hasFile('attachment')) {
            $filename = $this->storeAttachment($request, $data['date'], $data['area'] ?? null);
            if ($pest_control->attachment && $pest_control->attachment !== $filename) {
                PestControlFileStorage::delete($pest_control->attachment);
            }
            $data['attachment'] = $filename;
        } elseif ($removeAttachment) {
            if ($pest_control->attachment) {
                PestControlFileStorage::delete($pest_control->attachment);
            }
            $data['attachment'] = null;
        }

        $pest_control->update($data);

        if ($this->isApi($request)) {
            return $this->sendResponse($pest_control->fresh(), 'Pest Control berhasil diperbarui.');
        }

        return redirect()->route('pest_controls.index')->with('success', 'Pest Control berhasil diperbarui.');
    }

    public function destroy(Request $request, PestControl $pest_control): JsonResponse|RedirectResponse
    {
        $pest_control->delete(); // file S3 dihapus via model observer

        if ($this->isApi($request)) {
            return $this->sendResponse($pest_control, 'Pest Control berhasil dihapus.');
        }

        return redirect()->route('pest_controls.index')->with('success', 'Pest Control berhasil dihapus.');
    }

    public function destroy_batch(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer', 'exists:pest_controls,id'],
        ]);

        // Hapus per model (bukan query-delete) agar observer ikut hapus file S3.
        $records = PestControl::whereIn('id', $data['ids'])->get();
        foreach ($records as $record) {
            $record->delete();
        }

        if ($this->isApi($request)) {
            return $this->sendResponse(['deleted_count' => $records->count()], 'Pest Control berhasil dihapus.');
        }

        return redirect()->route('pest_controls.index')->with('success', 'Pest Control berhasil dihapus.');
    }

    private function applySearch(Builder $query, ?string $search): Builder
    {
        if ($search === null || $search === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($search) {
            $q->where('area', 'like', "%{$search}%")
                ->orWhere('desc', 'like', "%{$search}%")
                ->orWhere('attachment', 'like', "%{$search}%")
                ->orWhere('date', 'like', "%{$search}%");
        });
    }

    /**
     * @return array{date: string, area: string|null, desc: string|null, attachment: mixed, remove_attachment: mixed}
     */
    private function validatedData(Request $request): array
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'area' => ['nullable', 'string', 'max:100'],
            'desc' => ['nullable', 'string', 'max:255'],
            'attachment' => ['nullable', 'file', 'mimes:jpeg,png,jpg,webp,pdf', 'max:20480'],
            'remove_attachment' => ['nullable', 'boolean'],
        ]);

        $data['area'] = $data['area'] ?? null;
        $data['desc'] = $data['desc'] ?? null;

        return $data;
    }

    /**
     * Upload file lampiran langsung ke S3/R2, nama dibuat server-side:
     * {d-m-Y}_{area}_{random 5}.{ext} (cth: 17-11-2026_C01_AKSHJ.pdf).
     * Area disanitasi (non-alphanumeric jadi _) dan dipotong 30 karakter;
     * area kosong memakai placeholder NOAREA.
     *
     * @throws ValidationException bila file tidak tersimpan di S3/R2
     */
    private function storeAttachment(Request $request, string $date, ?string $area): string
    {
        $file = $request->file('attachment');
        $extension = strtolower($file->getClientOriginalExtension());
        if ($extension === 'jpeg') {
            $extension = 'jpg';
        }

        try {
            $dateStamp = Carbon::parse($date)->format('d-m-Y');
        } catch (\Throwable $e) {
            report($e);
            $dateStamp = $date;
        }

        $safeArea = rtrim(mb_substr(
            trim(preg_replace('/[^A-Za-z0-9]+/', '_', (string) ($area ?? '')), '_'),
            0,
            30
        ), '_');
        if ($safeArea === '') {
            $safeArea = 'NOAREA';
        }

        $filename = '';
        for ($i = 0; $i < 5; $i++) {
            $filename = $dateStamp.'_'.$safeArea.'_'.Str::upper(Str::random(5)).'.'.$extension;
            if (! PestControlFileStorage::exists($filename)) {
                break;
            }
        }

        try {
            $ok = PestControlFileStorage::put($filename, file_get_contents($file->getRealPath()));
        } catch (\Throwable $e) {
            report($e);
            $ok = false;
        }

        if (! $ok) {
            throw ValidationException::withMessages([
                'attachment' => ['Upload gagal, file tidak tersimpan di S3/R2.'],
            ]);
        }

        return $filename;
    }
}
