<?php

namespace App\Http\Controllers;

use App\Models\IzinEdar;
use App\Services\IzinEdarSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class IzinEdarController extends Controller
{
    protected IzinEdarSyncService $syncService;

    public function __construct(IzinEdarSyncService $syncService)
    {
        $this->syncService = $syncService;
        // Tulis/hapus wajib login (env_auth): baca (index/show/progress/files/download) tetap publik.
        $this->middleware('env_auth')->only([
            'sync', 'syncDownload', 'syncImport', 'syncStop', 'syncReset',
            'importBatch', 'deleteByKategori', 'deleteFile',
        ]);
    }

    public function index(Request $request): Response|JsonResponse
    {
        if ($request->wantsJson()) {
            $perPage = min((int) $request->input('per_page', 50), 200);
            $page = max((int) $request->input('page', 1), 1);

            $query = IzinEdar::query();

            if ($request->filled('kategori')) {
                $query->where('kategori', $request->kategori);
            }

            if ($request->filled('pendaftar')) {
                $query->where('pendaftar', $request->pendaftar);
            }

            if ($request->filled('pabrik')) {
                $query->where('pabrik', $request->pabrik);
            }

            if ($request->filled('search')) {
                $keyword = $request->search;
                $query->where(function ($q) use ($keyword) {
                    $q->where('nomor_izin_edar', 'like', "%{$keyword}%")
                        ->orWhere('merk', 'like', "%{$keyword}%")
                        ->orWhere('pendaftar', 'like', "%{$keyword}%")
                        ->orWhere('jenis_produk', 'like', "%{$keyword}%");
                });
            }

            $total = (clone $query)->count();

            // Kolom list sengaja ramping (tanpa TEXT alamat + kolom jarang tampil)
            // agar scan LIKE 100rb+ baris tetap ringan; detail lengkap via show().
            $data = $query->orderBy('id', 'desc')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get([
                    'id',
                    'kategori',
                    'nomor_izin_edar',
                    'tgl_terbit',
                    'tgl_exp',
                    'merk',
                    'jenis_produk',
                    'pendaftar',
                    'pabrik',
                ]);

            return response()->json([
                'data' => $data,
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => (int) ceil($total / $perPage),
            ]);
        }

        return Inertia::render('IzinEdar/Index', [
            'title' => 'Data Izin Edar',
            'filters' => $request->only(['search', 'page', 'kategori', 'pendaftar', 'pabrik']),
            'kategoriList' => ['AKD', 'AKL', 'PKD', 'PKL', 'Lainnya'],
        ]);
    }

    /**
     * Distinct options untuk filter searchable (pendaftar / pabrik).
     * GET /api/izin-edars/options?field=pendaftar&q=...&kategori=AKD&limit=50
     */
    public function options(Request $request): JsonResponse
    {
        $field = $request->input('field', 'pendaftar');

        if (! in_array($field, ['pendaftar', 'pabrik'])) {
            return response()->json([
                'success' => false,
                'message' => 'Field tidak valid. Pilihan: pendaftar, pabrik.',
            ], 422);
        }

        $q = trim((string) $request->input('q', ''));
        $limit = min(max((int) $request->input('limit', 50), 1), 100);

        $query = IzinEdar::query()
            ->whereNotNull($field)
            ->where($field, '!=', '');

        if ($request->filled('kategori')) {
            $query->where('kategori', $request->kategori);
        }

        if ($q !== '') {
            $query->where($field, 'like', "%{$q}%");
        }

        $values = $query->select($field)->distinct()
            ->orderBy($field)
            ->limit($limit)
            ->pluck($field)
            ->filter(fn ($v) => trim((string) $v) !== '')
            ->unique()
            ->values();

        return response()->json([
            'data' => $values->map(fn ($v) => ['value' => $v, 'label' => $v]),
        ]);
    }

    /**
     * Display the specified izin edar.
     * Mode JSON (axios) mengembalikan JSON; mode web redirect back (tidak ada halaman show).
     */
    public function show(Request $request, IzinEdar $izinEdar)
    {
        if ($request->wantsJson()) {
            return response()->json(['data' => $izinEdar]);
        }

        return back()->with('error', 'Halaman detail tidak tersedia.');
    }

    /**
     * Check the current sync progress from the JSON log.
     * GET /api/izin-edars/sync/progress
     */
    public function syncProgress(): JsonResponse
    {
        $log = $this->syncService->readLog();

        if (! $log) {
            return response()->json([
                'status' => 'idle',
                'message' => 'No sync has been started yet.',
                'is_stale' => false,
            ]);
        }

        // Progres global = rata-rata progres per kategori (0–100).
        // Jangan pakai totalImported/totalExpected mentah: kategori yang
        // masih jalan belum punya `total`, jadi rasionya bisa 100% prematur.
        $pcts = [];
        $totalImported = 0;
        $totalExpected = 0;
        $totalFiles = count($log['categories'] ?? []);
        foreach (($log['categories'] ?? []) as $cat) {
            $pcts[] = $this->syncService->categoryProgress(is_array($cat) ? $cat : []);
            $totalImported += $cat['imported'] ?? 0;
            $totalExpected += $cat['total'] ?? 0;
        }

        // Run selesai = 100%: kategori download-only berhenti di status
        // 'downloaded' (50% di categoryProgress), bukan 'imported'.
        $log['progress_percent'] = ($log['status'] ?? '') === 'completed'
            ? 100.0
            : ($pcts ? round(array_sum($pcts) / count($pcts), 1) : 0);
        $log['total_imported'] = $totalImported;
        $log['total_expected'] = $totalExpected;
        $log['total_files'] = $totalFiles;

        // Sisa baris + ETA: laju = jumlah EMA baris/detik kategori yang
        // sedang importing (dihitung per heartbeat, bukan rata-rata seumur
        // hidup — rata-rata lifetime kacau saat timer ke-reset retry/Lepas).
        $remaining = max($totalExpected - $totalImported, 0);
        $etaSeconds = null;
        $rate = 0.0;
        foreach (($log['categories'] ?? []) as $cat) {
            if (($cat['status'] ?? '') === 'importing' && isset($cat['rate_per_sec'])) {
                $rate += (float) $cat['rate_per_sec'];
            }
        }
        if (($log['status'] ?? '') === 'importing' && $remaining > 0 && $rate > 0) {
            $etaSeconds = (int) ceil($remaining / $rate);
        }
        $log['remaining'] = $remaining;
        $log['eta_seconds'] = $etaSeconds;
        $log['eta_human'] = IzinEdarSyncService::formatEta($etaSeconds);

        // Convenience flags for the frontend
        $activeStatuses = ['pending', 'downloading', 'importing'];
        $log['is_running'] = in_array($log['status'] ?? '', $activeStatuses);
        $log['can_stop'] = $log['is_running'];
        $log['can_start'] = ! $log['is_running'];

        // If stale, auto-mark as failed
        if (($log['is_stale'] ?? false) && in_array($log['status'] ?? '', ['pending', 'downloading', 'importing'])) {
            $msg = 'Sync timed out — no progress for '.IzinEdarSyncService::STALE_TIMEOUT_MINUTES.' minutes. Process was likely interrupted.';
            $this->syncService->markFailed($msg);
            $log['status'] = 'failed';
            $log['is_stale'] = false;
            $log['error'] = $msg;
        }

        return response()->json($log);
    }

    /**
     * Trigger a sync process.
     * POST /api/izin-edars/sync
     */
    public function sync(): JsonResponse
    {
        // Prevent duplicate runs
        if ($this->syncService->isRunning()) {
            $log = $this->syncService->readLog();

            return response()->json([
                'success' => false,
                'message' => 'A sync is already in progress.',
                'log' => $log,
                'can_stop' => true,
            ], 409);
        }

        $log = $this->syncService->startSync();

        return response()->json([
            'success' => true,
            'message' => 'Sync started. This process may take several minutes.',
            'log' => $log,
        ]);
    }

    /**
     * Trigger a download-only process from Kemkes (tanpa import ke DB).
     * POST /api/izin-edars/sync/download
     *
     * Import setelahnya manual via tombol Import ke DB (syncImport).
     */
    public function syncDownload(): JsonResponse
    {
        // Prevent duplicate runs
        if ($this->syncService->isRunning()) {
            $log = $this->syncService->readLog();

            return response()->json([
                'success' => false,
                'message' => 'A sync is already in progress.',
                'log' => $log,
                'can_stop' => true,
            ], 409);
        }

        $log = $this->syncService->startSync(false, true);

        return response()->json([
            'success' => true,
            'message' => 'Download started. This process may take several minutes.',
            'log' => $log,
        ]);
    }

    /**
     * Import-only dari file Excel yang sudah tersimpan di server (tanpa download ulang).
     * POST /api/izin-edars/sync/import {kategori?}
     */
    public function syncImport(Request $request): JsonResponse
    {
        // Prevent duplicate runs
        if ($this->syncService->isRunning()) {
            $log = $this->syncService->readLog();

            return response()->json([
                'success' => false,
                'message' => 'A sync is already in progress.',
                'log' => $log,
                'can_stop' => true,
            ], 409);
        }

        $kategori = $request->input('kategori');
        $kategori = $kategori ? strtoupper(trim((string) $kategori)) : null;
        if ($kategori && ! isset(IzinEdarSyncService::CATEGORIES[$kategori])) {
            return response()->json([
                'success' => false,
                'message' => "Kategori {$kategori} tidak dikenal.",
            ], 422);
        }

        $files = $this->syncService->checkExistingFiles();
        $targets = $kategori ? [$kategori] : array_keys($files);
        $available = array_filter($targets, fn ($k) => ($files[$k]['exists'] ?? false));
        if (empty($available)) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada file Excel yang tersimpan. Sync/download dulu.',
            ], 422);
        }

        $log = $this->syncService->startSync(true, false, $kategori);

        return response()->json([
            'success' => true,
            'message' => $kategori
                ? "Import {$kategori} dimulai dari file tersimpan."
                : 'Import dimulai dari file tersimpan.',
            'log' => $log,
        ]);
    }

    /**
     * Stop a running sync and allow the user to restart.
     * POST /api/izin-edars/sync/stop
     *
     * This sets a stop flag in the log (the job checks it between categories),
     * and attempts to delete the job from the queue so the worker stops it immediately.
     */
    public function syncStop(): JsonResponse
    {
        $log = $this->syncService->readLog();

        if (! $log || ! in_array($log['status'] ?? '', ['pending', 'downloading', 'importing'])) {
            return response()->json([
                'success' => true,
                'message' => 'No sync is currently running.',
                'log' => $log ?? ['status' => 'idle'],
            ]);
        }

        $log = $this->syncService->stopSync();

        return response()->json([
            'success' => true,
            'message' => 'Sync stopped. You can start a new sync now.',
            'log' => $log,
        ]);
    }

    /**
     * Force-reset a stuck sync log.
     * DELETE /api/izin-edars/sync/reset
     */
    public function syncReset(): JsonResponse
    {
        $log = $this->syncService->forceReset();

        return response()->json([
            'success' => true,
            'message' => 'Sync log has been reset. You can start a new sync now.',
            'log' => $log,
        ]);
    }

    /**
     * Check which Excel files from a previous download still exist on disk.
     * GET /api/izin-edars/sync/files
     */
    public function checkFiles(): JsonResponse
    {
        $files = $this->syncService->checkExistingFiles();

        $hasAny = collect($files)->contains('exists', true);

        return response()->json([
            'success' => true,
            'files' => $files,
            'has_any' => $hasAny,
            'message' => $hasAny
                ? 'File Excel ditemukan dan siap di-import.'
                : 'Tidak ada file Excel yang tersimpan. Silakan sync data terlebih dahulu.',
        ]);
    }

    /**
     * Receive a batch of pre-extracted rows from the client and upsert them.
     * POST /api/izin-edars/import-batch
     *
     * This is the client-side parsing approach: the browser reads the Excel
     * file with SheetJS and sends extracted data in batches.
     */
    public function importBatch(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'kategori' => 'required|string|in:AKD,AKL,PKD,PKL',
            'rows' => 'required|array|min:1|max:1000',
            'rows.*.nomor_izin_edar' => 'required|string',
        ], [
            'kategori.required' => 'Kategori wajib diisi.',
            'kategori.in' => 'Kategori tidak valid.',
            'rows.required' => 'Data baris wajib diisi.',
            'rows.max' => 'Maksimal 1000 baris per batch.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $kategori = $request->input('kategori');
        $rows = $request->input('rows');

        $allColumns = [
            'kategori',
            'nomor_izin_edar',
            'tgl_terbit',
            'tgl_exp',
            'merk',
            'jenis_produk',
            'pendaftar',
            'alamat_pendaftar',
            'pabrik',
            'alamat_pabrik',
            'sub_kategori',
            'kelompok_produk',
            'tipe',
            'kelas',
            'kelas_resiko',
            'pabrik2',
        ];

        $batch = [];
        foreach ($rows as $row) {
            $record = ['kategori' => $kategori];

            foreach ($allColumns as $col) {
                if ($col === 'kategori') {
                    continue;
                }

                $value = $row[$col] ?? null;

                // Trim strings
                if (is_string($value)) {
                    $value = trim($value);
                    if ($value === '') {
                        $value = null;
                    }
                }

                // Cap varchar columns to 255
                if ($value !== null && in_array($col, [
                    'tipe',
                    'merk',
                    'jenis_produk',
                    'pendaftar',
                    'pabrik',
                    'sub_kategori',
                    'kelompok_produk',
                    'kelas_resiko',
                ])) {
                    $value = mb_substr($value, 0, 255);
                }

                $record[$col] = $value;
            }

            if (! empty($record['nomor_izin_edar'])) {
                $batch[] = $record;
            }
        }

        if (empty($batch)) {
            return response()->json([
                'success' => true,
                'imported' => 0,
                'message' => 'Tidak ada data valid untuk diimport.',
            ]);
        }

        DB::table('izin_edars')->upsert(
            $batch,
            ['nomor_izin_edar'],
            array_diff($allColumns, ['nomor_izin_edar'])
        );

        return response()->json([
            'success' => true,
            'imported' => count($batch),
            'message' => count($batch).' baris berhasil diimport.',
        ]);
    }

    /**
     * Delete all izin edar records for a specific kategori.
     * DELETE /api/izin-edars/kategori/{kategori}
     */
    public function deleteByKategori(string $kategori): JsonResponse
    {
        $allowed = ['AKD', 'AKL', 'PKD', 'PKL'];

        if (! in_array(strtoupper($kategori), $allowed)) {
            return response()->json([
                'success' => false,
                'message' => 'Kategori tidak valid. Pilihan: '.implode(', ', $allowed),
            ], 422);
        }

        $kategori = strtoupper($kategori);
        $count = DB::table('izin_edars')->where('kategori', $kategori)->count();

        if ($count === 0) {
            return response()->json([
                'success' => true,
                'deleted' => 0,
                'message' => "Tidak ada data {$kategori} yang ditemukan.",
            ]);
        }

        DB::table('izin_edars')->where('kategori', $kategori)->delete();

        Log::info("[IzinEdar] Deleted {$count} records for kategori {$kategori}");

        return response()->json([
            'success' => true,
            'deleted' => $count,
            'message' => "{$count} data {$kategori} berhasil dihapus.",
        ]);
    }

    /**
     * Download the Excel file for a specific kategori.
     * GET /api/izin-edars/files/{kategori}/download
     */
    public function downloadFile(string $kategori): JsonResponse|BinaryFileResponse
    {
        $kategori = strtoupper($kategori);
        $path = $this->syncService->getFilePath($kategori);

        if (! $path) {
            return response()->json([
                'success' => false,
                'message' => 'Kategori tidak valid.',
            ], 422);
        }

        if (! File::exists($path)) {
            return response()->json([
                'success' => false,
                'message' => "File {$kategori} belum di-download. Silakan sync terlebih dahulu.",
            ], 404);
        }

        return response()->download($path, basename($path), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Delete the Excel file for a specific kategori from storage.
     * DELETE /api/izin-edars/files/{kategori}
     */
    public function deleteFile(string $kategori): JsonResponse
    {
        $kategori = strtoupper($kategori);
        $path = $this->syncService->getFilePath($kategori);

        if (! $path) {
            return response()->json([
                'success' => false,
                'message' => 'Kategori tidak valid.',
            ], 422);
        }

        if (! File::exists($path)) {
            return response()->json([
                'success' => true,
                'message' => "File {$kategori} sudah tidak ada.",
            ]);
        }

        $this->syncService->deleteFile($kategori);

        Log::info("[IzinEdar] Deleted file {$kategori} from storage");

        return response()->json([
            'success' => true,
            'message' => "File {$kategori} berhasil dihapus.",
        ]);
    }
}
