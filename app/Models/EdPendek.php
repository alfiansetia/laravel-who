<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EdPendek extends Model
{
    protected $guarded = ['id'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'report_date' => 'date:Y-m-d',
        'expiry_date' => 'date:Y-m-d',
        'expiry_is_month_only' => 'boolean',
        'qty' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Status ED terhadap satu tanggal laporan: 'expired', 'near'
     * (mendekati expired), atau null (jauh/putih). ED bulan-saja
     * dibandingkan per bulan karena tanggal simpannya selalu hari
     * terakhir bulan tsb: bulan laporan melewati bulan ED berarti
     * expired, bulan yang sama berarti mendekati expired.
     */
    public function expiryStatus(CarbonInterface $reportDate): ?string
    {
        if ($this->expiry_date === null) {
            return null;
        }

        $expiry = $this->expiry_date->copy()->startOfDay();
        $reportedAt = $reportDate->copy()->startOfDay();

        if ($this->expiry_is_month_only) {
            $expiryMonth = $expiry->format('Y-m');
            $reportedMonth = $reportedAt->format('Y-m');

            if ($reportedMonth > $expiryMonth) {
                return 'expired';
            }

            return $reportedMonth === $expiryMonth ? 'near' : null;
        }

        if ($expiry->lte($reportedAt)) {
            return 'expired';
        }

        return $expiry->year === $reportedAt->year && $expiry->month === $reportedAt->month ? 'near' : null;
    }

    /**
     * Unit induk, dicocokkan manual lewat code (bukan FK), mis. DJO.15-1205.
     */
    public function parentProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'parent_code', 'code');
    }
}
