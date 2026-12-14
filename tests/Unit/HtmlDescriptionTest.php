<?php

namespace Tests\Unit;

use App\Support\HtmlDescription;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HtmlDescriptionTest extends TestCase
{
    public function test_plain_text_is_kept_as_written(): void
    {
        $this->assertSame('Nouvelle description', HtmlDescription::sanitize('Nouvelle description'));
        $this->assertSame('Évaluation entre pairs.', HtmlDescription::sanitize('Évaluation entre pairs.'));
        $this->assertSame(
            "Concevoir une solution d'évaluation entre pairs.",
            HtmlDescription::sanitize("Concevoir une solution d'évaluation entre pairs."),
        );
    }

    public function test_empty_markup_is_stored_as_null(): void
    {
        $this->assertNull(HtmlDescription::sanitize(null));
        $this->assertNull(HtmlDescription::sanitize(''));
        $this->assertNull(HtmlDescription::sanitize('   '));
        $this->assertNull(HtmlDescription::sanitize('<p></p>'));
        $this->assertNull(HtmlDescription::sanitize('<p><br></p>'));
        $this->assertNull(HtmlDescription::sanitize('<p>&nbsp;</p>'));
        $this->assertNull(HtmlDescription::sanitize('<p></p><script>alert(1)</script>'));
    }

    public function test_formatting_is_kept_and_scripts_are_removed(): void
    {
        $clean = HtmlDescription::sanitize(
            '<h2>Objectif</h2><p>Un <strong>texte</strong> <em>soigné</em> et <a href="https://exemple.fr/guide" onclick="alert(1)">un lien</a>.</p><ul><li>Premier point</li><li>Second point</li></ul><ol><li>Étape</li></ol><h3>Suite</h3><script>alert(1)</script><img src=x onerror="alert(1)"><p onclick="alert(1)">Visible</p><a href="javascript:alert(1)">mauvais</a>',
        );

        $this->assertNotNull($clean);
        $this->assertStringContainsString('<h2>Objectif</h2>', $clean);
        $this->assertStringContainsString('<h3>Suite</h3>', $clean);
        $this->assertStringContainsString('<strong>texte</strong>', $clean);
        $this->assertStringContainsString('<em>soigné</em>', $clean);
        $this->assertStringContainsString('href="https://exemple.fr/guide"', $clean);
        $this->assertStringContainsString('rel="noopener noreferrer"', $clean);
        $this->assertStringContainsString('target="_blank"', $clean);
        $this->assertStringContainsString('<li>Premier point</li>', $clean);
        $this->assertStringContainsString('<li>Étape</li>', $clean);
        $this->assertStringContainsString('Visible', $clean);
        $lower = strtolower($clean);
        $this->assertStringNotContainsString('<script', $lower);
        $this->assertStringNotContainsString('javascript:', $lower);
        $this->assertStringNotContainsString('onerror', $lower);
        $this->assertStringNotContainsString('onclick', $lower);
        $this->assertStringNotContainsString('<img', $lower);
        $this->assertStringNotContainsString('alert(1)', $lower);
    }

    #[DataProvider('dangerousMarkup')]
    public function test_dangerous_markup_cannot_run(string $html): void
    {
        $clean = HtmlDescription::sanitize($html) ?? '';
        $lower = strtolower($clean);

        $this->assertStringNotContainsString('<script', $lower);
        $this->assertStringNotContainsString('javascript:', $lower);
        $this->assertStringNotContainsString('onerror', $lower);
        $this->assertStringNotContainsString('onload', $lower);
        $this->assertStringNotContainsString('<iframe', $lower);
        $this->assertStringNotContainsString('<svg', $lower);
        $this->assertStringNotContainsString('alert(1)', $lower);
    }

    public function test_sanitizing_twice_does_not_change_the_result(): void
    {
        $once = HtmlDescription::sanitize('<h2>Titre</h2><p>Un <strong>texte</strong> et <a href="https://exemple.fr">lien</a>.</p>');

        $this->assertSame($once, HtmlDescription::sanitize($once));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function dangerousMarkup(): array
    {
        return [
            'script' => ['<script>alert(1)</script><p>OK</p>'],
            'event handler' => ['<p onmouseover="alert(1)">OK</p>'],
            'javascript link' => ['<a href="javascript:alert(1)">OK</a>'],
            'data link' => ['<a href="data:text/html,<script>alert(1)</script>">OK</a>'],
            'protocol relative' => ['<a href="//evil.example/x">OK</a>'],
            'iframe' => ['<iframe src="javascript:alert(1)"></iframe><p>OK</p>'],
            'svg script' => ['<svg><script>alert(1)</script></svg><p>OK</p>'],
            'image error' => ['<img src=x onerror=alert(1)><p>OK</p>'],
            'style expression' => ['<p style="background:url(javascript:alert(1))">OK</p>'],
            'commented script' => ['<!-- <script>alert(1)</script> --><p>OK</p>'],
        ];
    }
}
