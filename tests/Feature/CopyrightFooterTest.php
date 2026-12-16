<?php

namespace Tests\Feature;

use App\Enums\InterfaceLocale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CopyrightFooterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_french_pages_show_the_copyright_footer(): void
    {
        $version = (string) config('studentlink.version');

        $this->assertMatchesRegularExpression('/^1\.\d+$/', $version);

        $footer = '© 2026 - Marc Augier version : '.$version;

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('copyright', $footer));

        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('copyright', $footer));

        $this->withSession(['guest_locale' => 'en'])
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('copyright', null));

        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('copyright', null));

        $student = User::factory()->create();

        $this->actingAs($student)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('copyright', $footer));

        $professor = User::factory()->professor()->create([
            'locale' => InterfaceLocale::French,
        ]);

        $this->actingAs($professor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('copyright', $footer));

        $englishProfessor = User::factory()->professor()->create([
            'locale' => InterfaceLocale::English,
        ]);

        $this->actingAs($englishProfessor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('copyright', null));

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('copyright', $footer));
    }
}
