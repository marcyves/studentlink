<?php

namespace App\Models;

use App\Support\UploadLimit;
use Illuminate\Database\Eloquent\Model;

class StudentLinkSetting extends Model
{
    protected $table = 'studentlink_settings';

    protected $fillable = [
        'require_registration_domain',
        'max_upload_megabytes',
    ];

    protected function casts(): array
    {
        return [
            'require_registration_domain' => 'boolean',
            'max_upload_megabytes' => 'integer',
        ];
    }

    public static function current(): self
    {
        return static::query()->firstOrCreate(
            [],
            [
                'require_registration_domain' => true,
                'max_upload_megabytes' => UploadLimit::DEFAULT_MEGABYTES,
            ],
        );
    }
}
