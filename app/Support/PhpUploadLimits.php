<?php

namespace App\Support;

/**
 * PHP must accept an upload before Laravel can validate it.
 * The default upload_max_filesize of 2M rejects a file before the
 * administrator's limit (20 MB by default) can run, and Laravel then shows
 * "The subject failed to upload." The ceiling below stays above the largest
 * size an administrator is allowed to set.
 */
final class PhpUploadLimits
{
    public const UPLOAD_MAX = '64M';

    public const POST_MAX = '70M';

    /**
     * @return list<string>
     */
    public static function serverDirectives(): array
    {
        return [
            '-d',
            'upload_max_filesize='.self::UPLOAD_MAX,
            '-d',
            'post_max_size='.self::POST_MAX,
        ];
    }

    public static function iniBytes(string $value): int
    {
        $value = trim($value);

        if ($value === '') {
            return 0;
        }

        $unit = strtolower($value[-1]);
        $number = (float) $value;
        $multiplier = match ($unit) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };

        return (int) round($number * $multiplier);
    }

    /**
     * Smallest PHP limit that still accepts the largest size an administrator can set.
     */
    public static function minimumBytes(): int
    {
        return UploadLimit::MAX_MEGABYTES * 1024 * 1024;
    }
}
