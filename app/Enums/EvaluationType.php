<?php

namespace App\Enums;

enum EvaluationType: string
{
    case Inter = 'inter';
    case Intra = 'intra';
    case Consultant = 'consultant';
    case Direction = 'direction';

    public function label(): string
    {
        return match ($this) {
            self::Inter => __('Inter-groupe'),
            self::Intra => __('Intra-groupe'),
            self::Consultant => __('Grille A · consultants'),
            self::Direction => __('Grille B · direction'),
        };
    }

    public function isRestitution(): bool
    {
        return $this === self::Consultant || $this === self::Direction;
    }

    public function targetsGroup(): bool
    {
        return $this !== self::Intra;
    }

    /**
     * Role of the student who fills this grid.
     */
    public function reviewerRole(): ?string
    {
        return match ($this) {
            self::Consultant => 'direction',
            self::Direction => 'consultant',
            default => null,
        };
    }
}
