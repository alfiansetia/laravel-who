<?php

namespace App\Services\Import;

use App\Services\Odoo\InteractsWithPicking;
use App\Services\Odoo\OdooClient;
use App\Services\Odoo\OdooDomain;

class RIServices
{
    use InteractsWithPicking;

    private const LIST_FIELDS = [
        'name', 'x_studio_no_do_manual', 'date', 'scheduled_date',
        'force_date', 'partner_id', 'location_dest_id', 'location_id',
        'origin', 'x_studio_tags', 'x_studio_field_0rSR5', 'priority_so',
        'note_to_wh', 'note_itr', 'invoice_state', 'group_id',
        'backorder_id', 'state', 'priority', 'picking_type_id',
        'move_ids_without_package', 'move_line_ids_without_package',
    ];

    private const MOVE_FIELDS = [
        'product_id', 'name', 'location_id', 'x_studio_lot',
        'x_studio_field_X7gbX', 'akl_id', 'exp_date', 'product_uom_qty',
        'quantity_done',
    ];

    public function __construct(
        private OdooClient $odoo,
        private int $gudangId = 1,
    ) {}

    /**
     * Gudang = picking_type_id Odoo (incoming per warehouse).
     * 1 = CENTER. Contoh lain: 756 BAD STOCK, 761 DEMO.
     */
    public function withGudang(int $gudangId): static
    {
        $clone = clone $this;
        $clone->gudangId = $gudangId;

        return $clone;
    }

    public function getAll(string $query = 'CENT/IN', int $limit = 80, int $offset = 0, string $note_search = '', string $product_search = ''): array
    {
        $query = trim($query) === '' ? 'CENT/IN' : $query;

        $domain = OdooDomain::and(
            ['picking_type_id', '=', $this->gudangId],
            OdooDomain::or(
                OdooDomain::ilike('name', $query),
                OdooDomain::ilike('origin', $query),
            ),
            OdooDomain::ilike('note_to_wh', $note_search),
        );

        if (trim($product_search) !== '') {
            $domain[] = ['product_id', 'ilike', trim($product_search)];
        }

        return $this->odoo->searchRead('stock.picking', $domain, self::LIST_FIELDS, $limit, $offset, '', [
            'active_id' => $this->gudangId,
            'active_ids' => [$this->gudangId],
            'params' => [
                'id' => 20468, 'action' => 384, 'active_id' => 1,
                'model' => 'stock.picking', 'view_type' => 'form', 'menu_id' => 241,
            ],
            'search_default_picking_type_id' => [$this->gudangId],
            'default_picking_type_id' => $this->gudangId,
            'contact_display' => 'partner_address',
            'search_default_available' => 1,
            'search_disable_custom_filters' => true,
        ]);
    }

    public function detail(int $id): array
    {
        $res = $this->odoo->readOne('stock.picking', $id, [
            'id', 'is_locked', 'show_mark_as_todo', 'show_check_availability',
            'show_validate', 'show_lots_text', 'cancel_done_picking',
            'picking_type_code', 'show_operations', 'move_line_exist',
            'has_packages', 'state', 'picking_type_entire_packs',
            'has_scrap_move', 'has_tracking', 'name', 'x_studio_field_2kd16',
            'x_studio_no_do_manual', 'partner_id', 'partner_address',
            'partner_address2', 'partner_address3', 'partner_address4',
            'x_studio_customer', 'bill_to', 'delivery_manual',
            'ekspedisi_id', 'x_studio_update_eta', 'pp', 'ppk',
            'location_id', 'kurir_id', 'kurir_state', 'tanggal_sampai',
            'tanggal_persetujuan', 'location_dest_id', 'picking_type_id',
            'backorder_id', 'date', 'force_date', 'x_studio_date',
            'date_done', 'confirmation_date_so', 'print_x_studio_date',
            'print_tanggal_sampai', 'tgl_bast', 'origin',
            'x_studio_id_paket', 'x_studio_no_po', 'x_studio_no_ska',
            'itr_id', 'invoice_state', 'cancel_reason', 'note_itr',
            'receipts_date', 'no_po', 'no_aks', 'no_ska', 'no_sph',
            'no_si', 'tgl_akhir_kontrak', 'note_to_wh', 'priority_so',
            'owner_id', 'penanggung_jawab', 'jumlah_hari', 'partner',
            'schedule_id', 'move_line_ids_without_package',
            'package_level_ids_details', 'immediate_transfer',
            'move_ids_without_package', 'package_level_ids', 'move_type',
            'sale_id', 'company_id', 'group_id', 'scheduled_date',
            'priority', 'note', 'move_temp_id', 'message_follower_ids',
            'activity_ids', 'message_ids', 'message_attachment_count',
            'display_name',
        ], [
            'active_model' => 'stock.picking.type',
            'active_id' => $this->gudangId,
            'active_ids' => [$this->gudangId],
            'search_default_picking_type_id' => [$this->gudangId],
            'default_picking_type_id' => $this->gudangId,
            'contact_display' => 'partner_address',
            'search_default_available' => 1,
            'search_disable_custom_filters' => true,
            'bin_size' => true,
        ]);

        try {
            $res['move_without_package_detail'] = $this->getMoves($res['move_ids_without_package'] ?? []);
            $res['move_line_ids_without_package_detail'] = $this->getOrderLinesDetail($res['move_line_ids_without_package'] ?? []);
        } catch (\Throwable) {
            $res['move_without_package_detail'] = [];
            $res['move_line_ids_without_package_detail'] = [];
        }

        return $res;
    }

    /** @return array<int, array> */
    public function getMoves(array $line): array
    {
        return $this->odoo->read('stock.move', $line, self::MOVE_FIELDS, [
            'tz' => 'GMT',
            'active_model' => 'stock.picking.type',
            'active_id' => 2,
            'active_ids' => [2],
            'search_default_picking_type_id' => [2],
            'default_picking_type_id' => 2,
            'contact_display' => 'partner_address',
            'search_default_available' => 1,
            'search_disable_custom_filters' => true,
            'picking_type_code' => 'outgoing',
        ]);
    }

    /** @return array<int, array> */
    public function getOrderLines(array $line): array
    {
        return $this->getMoves($line);
    }

    /**
     * Daftar RI lain dalam satu PO (origin), cancel dikecualikan.
     *
     * @return array{records: array, length: int}
     */
    public function findByOrigin(string $origin, int $limit = 200): array
    {
        $origin = trim($origin);
        if ($origin === '') {
            return ['records' => [], 'length' => 0];
        }

        return $this->odoo->searchRead('stock.picking', [
            ['origin', '=', $origin],
            ['state', '!=', 'cancel'],
        ], ['id', 'name', 'origin', 'state'], $limit, 0, 'name asc', [
            'active_id' => $this->gudangId,
            'active_ids' => [$this->gudangId],
            'search_default_picking_type_id' => [$this->gudangId],
            'default_picking_type_id' => $this->gudangId,
            'contact_display' => 'partner_address',
            'search_default_available' => 1,
            'search_disable_custom_filters' => true,
        ]);
    }

    /**
     * Urutan RI saat ini di antara RI non-cancel satu PO.
     * Diurut nama ascending (CENT/IN/02587 → 1, 02588 → 2, ...).
     *
     * @return array{position: int, total: int}|null null bila tunggal/tak ketemu.
     */
    public function sequenceByOrigin(string $origin, int $currentId = 0, string $currentName = ''): ?array
    {
        $origin = trim($origin);
        $currentName = trim($currentName);
        if ($origin === '' || ($currentId <= 0 && $currentName === '')) {
            return null;
        }

        $result = $this->findByOrigin($origin);
        $records = $result['records'] ?? [];
        if (! is_array($records) || $records === []) {
            return null;
        }

        // Sabuk pengaman: domain sudah != cancel, saring lagi di PHP.
        $records = array_values(array_filter($records, function ($r) {
            if (! is_array($r)) {
                return false;
            }

            return strtolower(trim((string) ($r['state'] ?? ''))) !== 'cancel';
        }));

        if (count($records) <= 1) {
            return null;
        }

        usort($records, function ($a, $b) {
            $cmp = strnatcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
            if ($cmp !== 0) {
                return $cmp;
            }

            return (int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0);
        });

        $position = null;
        foreach (array_values($records) as $i => $r) {
            if ($currentId > 0 && (int) ($r['id'] ?? 0) === $currentId) {
                $position = $i + 1;

                break;
            }
            if ($currentName !== '' && trim((string) ($r['name'] ?? '')) === $currentName) {
                // Fallback bila id tak cocok (mis. beda gudang) — catat, lanjut cari id dulu.
                $position ??= $i + 1;
            }
        }

        // Bila id cocok di putaran lain, utamakan id: cari ulang pasti.
        if ($currentId > 0) {
            foreach (array_values($records) as $i => $r) {
                if ((int) ($r['id'] ?? 0) === $currentId) {
                    $position = $i + 1;

                    break;
                }
            }
        }

        if ($position === null) {
            return null;
        }

        return ['position' => $position, 'total' => count($records)];
    }
}
