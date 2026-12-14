<?php

namespace App\Enums;

enum RestitutionStatus: string
{
    case Draft = 'draft';
    case Launched = 'launched';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('En préparation'),
            self::Launched => __('Lancée'),
        };
    }
}
