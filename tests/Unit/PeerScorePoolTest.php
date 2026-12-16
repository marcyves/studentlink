<?php

namespace Tests\Unit;

use App\Support\PeerScorePool;
use PHPUnit\Framework\TestCase;

class PeerScorePoolTest extends TestCase
{
    public function test_the_default_pool_is_targets_times_half_the_max_and_at_least_one(): void
    {
        $this->assertSame(20, PeerScorePool::size(4, 10));
        $this->assertSame(5, PeerScorePool::size(1, 10));
        $this->assertSame(6, PeerScorePool::size(3, 5));
        $this->assertSame(4, PeerScorePool::size(4, 3));
        $this->assertSame(1, PeerScorePool::size(1, 1));
        $this->assertSame(1, PeerScorePool::size(0, 10));
        $this->assertSame(20, PeerScorePool::size(4, 10, null));
    }

    public function test_a_professor_number_replaces_the_formula(): void
    {
        $this->assertSame(7, PeerScorePool::size(4, 10, 7));
        $this->assertSame(7, PeerScorePool::size(1, 1, 7));
        $this->assertSame(12, PeerScorePool::size(8, 4, 12));
        $this->assertSame(1, PeerScorePool::size(4, 10, 0));
    }
}
