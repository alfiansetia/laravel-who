<?php

namespace App\Models;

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
     * Unit induk, dicocokkan manual lewat code (bukan FK), mis. DJO.15-1205.
     */
    public function parentProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'parent_code', 'code');
    }
}
