<?php

namespace App\Support;

use Collator;

class FrenchSort
{
    public function compare(string $left, string $right): int
    {
        $collator = $this->collator();

        if ($collator instanceof Collator) {
            $result = $collator->compare($left, $right);

            if (is_int($result)) {
                return $result;
            }
        }

        return strnatcasecmp($left, $right);
    }

    private function collator(): ?Collator
    {
        static $collator;

        if ($collator === null) {
            $created = class_exists(Collator::class) ? Collator::create('fr_FR') : null;
            $collator = $created instanceof Collator ? $created : false;
        }

        return $collator instanceof Collator ? $collator : null;
    }
}
