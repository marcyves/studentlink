<?php

namespace Tests\Unit;

use App\Enums\SubjectMode;
use App\Models\Group;
use App\Models\Project;
use App\Support\SameSubjectGroups;
use Tests\TestCase;

class SameSubjectGroupsTest extends TestCase
{
    public function test_only_a_shared_subject_file_on_a_multi_subject_project_is_hidden(): void
    {
        $perGroup = new Project(['subject_mode' => SubjectMode::PerGroup]);
        $shared = new Project(['subject_mode' => SubjectMode::Shared]);
        $talvence = $this->group(1, 'subjects/talvence.pdf');
        $sameFile = $this->group(2, 'subjects/talvence.pdf');
        $sameName = $this->group(3, 'subjects/talvence-copy.pdf');
        $blank = $this->group(4, null);
        $alsoBlank = $this->group(5, null);

        $this->assertTrue(SameSubjectGroups::share($perGroup, $talvence, $sameFile));
        $this->assertFalse(SameSubjectGroups::share($perGroup, $talvence, $sameName));
        $this->assertFalse(SameSubjectGroups::share($perGroup, $talvence, $blank));
        $this->assertFalse(SameSubjectGroups::share($perGroup, $blank, $alsoBlank));
        $this->assertFalse(SameSubjectGroups::share($perGroup, $talvence, $talvence));
        $this->assertFalse(SameSubjectGroups::share($shared, $talvence, $sameFile));
        $this->assertFalse(SameSubjectGroups::share(null, $talvence, $sameFile));
    }

    private function group(int $id, ?string $path): Group
    {
        $group = new Group([
            'subject_file_path' => $path,
            'subject_original_name' => $path === null ? null : 'talvence.pdf',
        ]);
        $group->id = $id;

        return $group;
    }
}
