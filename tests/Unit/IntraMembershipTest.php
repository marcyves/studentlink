<?php

namespace Tests\Unit;

use App\Models\Group;
use App\Models\User;
use App\Support\IntraMembership;
use Tests\TestCase;

class IntraMembershipTest extends TestCase
{
    public function test_only_people_who_still_share_a_group_count(): void
    {
        $former = $this->group(1, 2);
        $current = $this->group(1, 3);

        $this->assertTrue(IntraMembership::together([$former, $current], 1, 2));
        $this->assertTrue(IntraMembership::together([$former, $current], 1, 3));
        $this->assertFalse(IntraMembership::together([$current], 1, 2));
        $this->assertFalse(IntraMembership::together([$current], 1, 1));
        $this->assertFalse(IntraMembership::together([$current], 1, null));
        $this->assertFalse(IntraMembership::together([], 1, 2));
    }

    private function group(int ...$memberIds): Group
    {
        $group = new Group;
        $group->setRelation('members', collect($memberIds)->map(function (int $id) {
            $user = new User;
            $user->id = $id;

            return $user;
        }));

        return $group;
    }
}
