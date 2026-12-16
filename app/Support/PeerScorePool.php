<?php

namespace App\Support;

class PeerScorePool
{
    public const int MAX = 1000;

    /**
     * Points a student may distribute for one criterion across one set of targets.
     *
     * Without a professor number, the pool is the target count times floor(max / 2),
     * and at least 1. A number on the peer rubric replaces that result for every
     * criterion. Restitution grids stay on a 1-4 scale and pass null.
     */
    public static function size(int $targetCount, int $maxScore, ?int $pointsToDistribute = null): int
    {
        if ($pointsToDistribute !== null) {
            return max(1, $pointsToDistribute);
        }

        return max(1, $targetCount * intdiv(max(0, $maxScore), 2));
    }
}
