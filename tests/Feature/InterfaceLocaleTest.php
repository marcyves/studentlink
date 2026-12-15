<?php

namespace Tests\Feature;

use App\Enums\InterfaceLocale;
use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InterfaceLocaleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_guests_start_in_french_and_admins_stay_in_french(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('lang="fr"', false)
            ->assertInertia(fn (Assert $page) => $page
                ->where('locale', 'fr')
                ->where('translations', [])
                ->where('locales', [
                    ['value' => 'fr', 'label' => 'Français'],
                    ['value' => 'en', 'label' => 'English'],
                    ['value' => 'it', 'label' => 'Italiano'],
                    ['value' => 'es', 'label' => 'Español'],
                ]));

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->withSession(['guest_locale' => 'en'])
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'fr'));
    }

    public function test_guest_can_switch_language_and_public_pages_keep_it(): void
    {
        $tagline = 'Plateforme de collaboration académique. Autonomie étudiante, évaluation par les pairs, supervision enseignante.';

        $this->from('/')->patch(route('locale.update'), ['locale' => 'en'])
            ->assertRedirect('/')
            ->assertSessionHas('guest_locale', 'en');

        $this->get('/')
            ->assertOk()
            ->assertSee('lang="en"', false)
            ->assertInertia(fn (Assert $page) => $page
                ->where('locale', 'en')
                ->where('translations.Connexion', 'Log in')
                ->where('translations.Langue', 'Language')
                ->where('translations', fn ($translations) => $translations->get($tagline) === 'Academic collaboration platform. Student autonomy, peer assessment, teacher supervision.'));

        $this->get('/')
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'en'));

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('lang="en"', false)
            ->assertInertia(fn (Assert $page) => $page
                ->where('locale', 'en')
                ->where('translations.Connexion', 'Log in')
                ->where('locales', []));

        $this->get(route('register'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'en'));

        $this->get(route('password.request'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'en'));

        $this->from('/login')->post(route('login'), [
            'email' => 'personne@example.com',
            'password' => 'secret-password',
        ])->assertSessionHasErrors([
            'email' => 'These credentials do not match our records.',
        ]);

        foreach (['it' => 'Accedi', 'es' => 'Iniciar sesión', 'fr' => null] as $locale => $loginLabel) {
            $this->from('/')->patch(route('locale.update'), ['locale' => $locale])
                ->assertRedirect('/')
                ->assertSessionHas('guest_locale', $locale);

            $this->get(route('login'))
                ->assertOk()
                ->assertSee('lang="'.$locale.'"', false)
                ->assertInertia(function (Assert $page) use ($locale, $loginLabel) {
                    $page->where('locale', $locale);

                    if ($loginLabel === null) {
                        $page->where('translations', []);
                    } else {
                        $page->where('translations.Connexion', $loginLabel);
                    }
                });
        }
    }

    public function test_guest_locale_rejects_an_unknown_language(): void
    {
        $this->from('/')->patch(route('locale.update'), ['locale' => 'en'])
            ->assertSessionHas('guest_locale', 'en');

        $this->from('/')->patch(route('locale.update'), ['locale' => 'de'])
            ->assertSessionHasErrors('locale')
            ->assertSessionHas('guest_locale', 'en');

        $this->get('/')
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'en'));
    }

    public function test_guest_language_does_not_override_signed_in_roles(): void
    {
        $professor = User::factory()->professor()->create([
            'locale' => InterfaceLocale::Italian,
        ]);
        $student = User::factory()->create();
        $course = Course::create([
            'professor_id' => $professor->id,
            'title' => 'Corso di prova',
            'code' => 'IT-2',
            'join_code' => 'PROVA1',
        ]);
        $student->courses()->attach($course->id);
        $admin = User::factory()->admin()->create();

        $this->from('/')->patch(route('locale.update'), ['locale' => 'en'])
            ->assertSessionHas('guest_locale', 'en');

        $this->actingAs($student)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('locale', 'it')
                ->where('translations.Tableau de bord', 'Bacheca')
                ->where('locales', []));

        $this->actingAs($student)
            ->patch(route('locale.update'), ['locale' => 'es'])
            ->assertRedirect(route('dashboard'));

        $this->actingAs($student)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'it'));

        $this->assertSame('en', session('guest_locale'));

        $this->actingAs($professor)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('locale', 'it')
                ->where('translations.Nouveau cours', 'Nuovo corso')
                ->where('courses.0.title', 'Corso di prova'));

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'fr'));

        $this->actingAs($admin)
            ->post(route('logout'));

        $this->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'fr'));
    }

    public function test_student_without_a_course_ignores_the_guest_language(): void
    {
        $student = User::factory()->create();

        $this->from('/')->patch(route('locale.update'), ['locale' => 'es']);

        $this->actingAs($student)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('locale', 'fr')
                ->where('translations', []));
    }

    public function test_professor_language_drives_their_interface_and_their_students(): void
    {
        $professor = User::factory()->professor()->create([
            'locale' => InterfaceLocale::Italian,
        ]);
        $student = User::factory()->create();
        $course = Course::create([
            'professor_id' => $professor->id,
            'title' => 'Corso',
            'code' => 'IT-1',
            'join_code' => 'ITALIA',
        ]);
        $student->courses()->attach($course->id);

        $this->actingAs($professor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('lang="it"', false)
            ->assertInertia(fn (Assert $page) => $page
                ->where('locale', 'it')
                ->where('translations.Nouveau cours', 'Nuovo corso')
                ->has('locales', 4));

        $this->actingAs($student)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('locale', 'it')
                ->where('translations.Tableau de bord', 'Bacheca')
                ->where('locales', []));
    }

    public function test_student_without_a_course_stays_in_french(): void
    {
        $student = User::factory()->create();

        $this->actingAs($student)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('locale', 'fr')
                ->where('translations', []));
    }

    public function test_latest_course_wins_when_professors_use_different_languages(): void
    {
        $italian = User::factory()->professor()->create([
            'locale' => InterfaceLocale::Italian,
        ]);
        $spanish = User::factory()->professor()->create([
            'locale' => InterfaceLocale::Spanish,
        ]);
        $student = User::factory()->create();

        $older = Course::create([
            'professor_id' => $italian->id,
            'title' => 'Vecchio',
            'code' => 'OLD',
            'join_code' => 'OLD1',
        ]);
        $newer = Course::create([
            'professor_id' => $spanish->id,
            'title' => 'Nuevo',
            'code' => 'NEW',
            'join_code' => 'NEW1',
        ]);

        $student->courses()->attach($older->id, [
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);
        $student->courses()->attach($newer->id, [
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($student)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('locale', 'es')
                ->where('translations.Tableau de bord', 'Panel'));
    }

    public function test_only_a_professor_can_change_the_interface_language(): void
    {
        $professor = User::factory()->professor()->create();
        $student = User::factory()->create();

        $this->actingAs($student)
            ->patch(route('professor.locale.update'), ['locale' => 'en'])
            ->assertForbidden();

        $this->actingAs($professor)
            ->patch(route('professor.locale.update'), ['locale' => 'xx'])
            ->assertSessionHasErrors('locale');

        $this->actingAs($professor)
            ->patch(route('professor.locale.update'), ['locale' => 'en'])
            ->assertRedirect();

        $this->assertSame(InterfaceLocale::English, $professor->fresh()->locale);

        $this->actingAs($professor)
            ->post(route('professor.courses.store'), [
                'title' => 'English course',
                'code' => 'EN-1',
                'join_code' => 'ENGLISH',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Course created.');
    }
}
