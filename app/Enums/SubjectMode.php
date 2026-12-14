<?php

namespace App\Enums;

enum SubjectMode: string
{
    case Shared = 'shared';
    case PerGroup = 'per_group';

    public function label(): string
    {
        return match ($this) {
            self::Shared => __('Sujet unique'),
            self::PerGroup => __('Sujets par groupe'),
        };
    }
}
