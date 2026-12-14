<?php

namespace App\Support;

use App\Enums\DeliverableType;

/**
 * PHP must accept an upload before Laravel can validate it.
 * The default upload_max_filesize of 2M rejects a subject PDF that this
 * application already allows (up to 10 MiB), and the same limit rejects
 * video deliverables (up to 50 MiB). PHP then reports UPLOAD_ERR_INI_SIZE
 * and Laravel shows "The subject failed to upload."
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
     * Smallest limit that still accepts every upload the application allows.
     */
    public static function minimumBytes(): int
    {
        $kilobytes = max(
            10 * 1024,
            DeliverableType::Video->maxKilobytes() ?? 0,
        );

        return $kilobytes * 1024;
    }
}
