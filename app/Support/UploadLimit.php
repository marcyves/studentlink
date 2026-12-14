<?php

namespace App\Support;

use App\Models\StudentLinkSetting;

/**
 * Application upload cap chosen by an administrator.
 * It cannot raise PHP's upload_max_filesize. The configurable maximum stays
 * under that ceiling so Laravel still receives the file and can reject it.
 */
final class UploadLimit
{
    public const DEFAULT_MEGABYTES = 20;

    public const MIN_MEGABYTES = 1;

    public const MAX_MEGABYTES = 50;

    public static function megabytes(): int
    {
        $value = (int) StudentLinkSetting::current()->max_upload_megabytes;

        return min(self::MAX_MEGABYTES, max(self::MIN_MEGABYTES, $value));
    }

    public static function kilobytes(): int
    {
        return self::megabytes() * 1024;
    }
}
