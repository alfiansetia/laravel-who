<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KarganUnitItem extends Model
{
    protected $guarded = ['id'];

    public function unit()
    {
        return $this->belongsTo(KarganUnit::class, 'kargan_unit_id');
    }
}
