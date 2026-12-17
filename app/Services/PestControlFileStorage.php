<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;

/**
 * Penyimpanan file lampiran PestControl di S3/R2 (prefix pest-control/).
 *
 * Mengikuti AklFileStorage: upload langsung ke S3 tanpa fallback local,
 * dan url() tidak pernah HeadObject (menghindari 403 R2 saat serialisasi).
 */
class PestControlFileStorage
{
    public const DISK = 's3';

    public const PREFIX = 'pest-control/';

    public static function key(string $filename): string
    {
        return self::PREFIX.ltrim($filename, '/');
    }

    public static function put(string $filename, string $contents): bool
    {
        return Storage::disk(self::DISK)->put(self::key($filename), $contents, 'public');
    }

    public static function get(string $filename): ?string
    {
        try {
            return Storage::disk(self::DISK)->get(self::key($filename));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public static function exists(string $filename): bool
    {
        try {
            return Storage::disk(self::DISK)->exists(self::key($filename));
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    public static function isS3Configured(): bool
    {
        return ! empty(config('filesystems.disks.s3.bucket'));
    }

    public static function url(?string $filename): ?string
    {
        if (! $filename) {
            return null;
        }

        if (! self::isS3Configured()) {
            return null;
        }

        try {
            return Storage::disk(self::DISK)->url(self::key($filename));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public static function delete(string $filename): void
    {
        try {
            Storage::disk(self::DISK)->delete(self::key($filename));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function mime(string $filename): string
    {
        return match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
    }
}
