<?php

namespace App\Http\Controllers;

use App\Models\Apar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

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

            $query = Apar::query();

            if ($request->filled('search')) {
                $keyword = $request->string('search')->toString();
                $query->where(function ($q) use ($keyword) {
                    $q->where('area', 'like', "%{$keyword}%")
                        ->orWhere('jenis', 'like', "%{$keyword}%")
                        ->orWhere('desc', 'like', "%{$keyword}%");
                });
            }

            $total = (clone $query)->count();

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
