<?php

namespace App\Models;

use App\Services\PestControlFileStorage;
use Illuminate\Database\Eloquent\Model;

class PestControl extends Model
{
    protected $fillable = [
        'date',
        'area',
        'desc',
        'attachment',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
    ];

    protected $appends = ['attachment_url', 'is_pdf'];

    protected static function boot(): void
    {
        parent::boot();

        static::deleting(function (PestControl $pestControl): void {
            if ($pestControl->attachment) {
                PestControlFileStorage::delete($pestControl->attachment);
            }
        });
    }

    public function getAttachmentUrlAttribute(): ?string
    {
        return PestControlFileStorage::url($this->attachment);
    }

    public function getIsPdfAttribute(): bool
    {
        return $this->attachment
            && strtolower(pathinfo($this->attachment, PATHINFO_EXTENSION)) === 'pdf';
    }
}
