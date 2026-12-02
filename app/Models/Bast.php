<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Bast extends Model
{
    use HasFactory;

    protected $fillable = ['no', 'do', 'name', 'address', 'city'];

    public function details(): HasMany
    {
        return $this->hasMany(DetailBast::class, 'bast_id')->orderBy('order');
    }

    public static function nextNo(): int
    {
        return (int) (static::max('no') ?? 0) + 1;
    }

    /**
     * Buat BAST dengan `no` increment yang aman dari race-condition.
     * Kalau `no` sudah diisi manual, dipakai apa adanya.
     */
    public static function createWithNextNo(array $attributes): static
    {
        return DB::transaction(function () use ($attributes) {
            if (empty($attributes['no'])) {
                $last = static::query()->orderByDesc('no')->lockForUpdate()->value('no');
                $attributes['no'] = ((int) ($last ?? 0)) + 1;
            }

            return static::create($attributes);
        });
    }
}
