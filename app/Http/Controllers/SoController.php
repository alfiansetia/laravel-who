<?php

namespace App\Http\Controllers;

use App\Services\DoServices;
use App\Services\SoServices;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

class SoController extends Controller
{
    public function index(Request $request, SoServices $so)
    {
        if ($request->wantsJson()) {
            $perPage = max((int) $request->input('per_page', 10), 1);
            $page = max((int) $request->input('page', 1), 1);
            $offset = ($page - 1) * $perPage;
            $search = (string) ($request->input('search') ?? '');
            $note_search = (string) ($request->input('note_search') ?? '');
            $product_search = (string) ($request->input('product_search') ?? '');
            $filter = $request->input('filter');
            $filters = [];
            if ($filter == 'print_ok') {
                $filters = [
                    [
                        'note_to_wh',
                        'not ilike',
                        'PRINT OK',
                    ],
                ];
            }
            if (! empty($note_search)) {
                $filters[] = [
                    'note_to_wh',
                    'ilike',
                    $note_search,
                ];
            }

            $response = $so->getAll($search, $perPage, $offset, $filters, $product_search);
            $total = Arr::get($response, 'length', 0);
            $data = Arr::get($response, 'records', []);

            return response()->json([
                'data' => $data,
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => $perPage > 0 ? (int) ceil($total / $perPage) : 0,
            ]);
        }

        return Inertia::render('So/Index', [
            'title' => 'SO',
            'filters' => $request->only(['search', 'page', 'note_search', 'filter', 'product_search']),
        ]);
    }

    public function detail(int $id, SoServices $so)
    {
        $id = intval($id);
        $response = $so->detail($id);

        return $this->sendResponse($response);
    }

    /**
     * Monitor SO yang masuk DO Center per tanggal confirmation (WIB).
     * Frontend kirim satu tanggal (Y-m-d); backend expand ke range UTC
     * 00:00:00–23:59:59 WIB untuk filter confirmation_date_so.
     */
    public function cekDo(Request $request, DoServices $do, SoServices $so)
    {
        $perPage = min(max((int) $request->input('per_page', 200), 1), 500);
        $page = max((int) $request->input('page', 1), 1);
        $offset = ($page - 1) * $perPage;
        $search = (string) ($request->input('search') ?? '');

        $date = (string) ($request->input('date') ?? '');
        try {
            $day = Carbon::createFromFormat('Y-m-d', $date, 'Asia/Jakarta');
            if (! $day || $day->format('Y-m-d') !== $date) {
                throw new \InvalidArgumentException('Tanggal tidak valid');
            }
        } catch (\Throwable) {
            $date = now('Asia/Jakarta')->format('Y-m-d');
        }

        $fromUtc = Carbon::createFromFormat('Y-m-d H:i:s', $date.' 00:00:00', 'Asia/Jakarta')
            ->utc()->format('Y-m-d H:i:s');
        $toUtc = Carbon::createFromFormat('Y-m-d H:i:s', $date.' 23:59:59', 'Asia/Jakarta')
            ->utc()->format('Y-m-d H:i:s');

        $response = $do->withGudang(2)->getAll($search, $perPage, $offset, '', '', $fromUtc, $toUtc);
        $total = Arr::get($response, 'length', 0);
        $data = Arr::get($response, 'records', []);

        // Enrich note WH milik SO (sale.order) — DO (stock.picking) dan SO
        // punya note_to_wh masing-masing. Batch 1x read agar tidak N+1.
        $saleIds = collect($data)
            ->map(fn ($row) => Arr::get($row, 'sale_id.0'))
            ->filter(fn ($v) => is_numeric($v))
            ->map(fn ($v) => (int) $v)
            ->unique()->values()->all();
        $soNotes = $so->getNotesMap($saleIds);
        foreach ($data as $i => $row) {
            $saleId = (int) Arr::get($row, 'sale_id.0', 0);
            $data[$i]['note_to_wh_so'] = $soNotes[$saleId] ?? '';
        }

        return response()->json([
            'data' => $data,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $perPage > 0 ? (int) ceil($total / $perPage) : 0,
            'date' => $date,
        ]);
    }

    public function mark_as_print(Request $request, int $id, SoServices $so)
    {
        $id = intval($id);
        $new_note = "PRINT OK\n".($request->note ?? '');
        $response = $so->writeNote($id, $new_note);

        if ($request->wantsJson()) {
            return $this->sendResponse($response, 'Success mark as print');
        }

        return redirect()->back()->with('success', 'Success mark as print');
    }

    public function mark_as_unprint(Request $request, int $id, SoServices $so)
    {
        $id = intval($id);
        $note = $request->note ?? '';
        // Hapus "PRINT OK" secara case-insensitive dan bersihkan spasi/newline di sekitarnya
        $new_note = preg_replace('/PRINT OK\s*/i', '', $note);
        $new_note = trim($new_note);

        $response = $so->writeNote($id, $new_note);

        if ($request->wantsJson()) {
            return $this->sendResponse($response, 'Success mark as unprint');
        }

        return redirect()->back()->with('success', 'Success mark as unprint');
    }

    public function print($id, SoServices $so)
    {
        $data = $so->detail($id);
        if (! isset($data['id'])) {
            return redirect()->route('so.index')->with('error', 'Data Tidak Ditemukan');
        }

        return view('so.print', compact('data'));
    }
}
