<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KarganUnit extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'masa' => 'integer',
    ];

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function items()
    {
        return $this->hasMany(KarganUnitItem::class)->orderBy('id');
    }

    public function masaLabel(): string
    {
        $masa = (int) ($this->masa ?? 1);

        return $masa.' Tahun';
    }
}
